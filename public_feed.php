<?php

/** Общий загрузчик публичного канала: работает без Битрикса и авторизации в Telegram. */
final class TelegramPublicFeed
{
    public static function domain(string $value): string
    {
        $value = strtolower(trim($value));
        if (strpos($value, '://') === false) $value = 'https://' . $value;
        $parts = parse_url($value);
        $host = $parts['host'] ?? '';
        if (!$parts || !in_array($parts['scheme'] ?? '', ['https', 'http'], true)
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['port']) || isset($parts['query']) || isset($parts['fragment'])
            || !in_array($parts['path'] ?? '', ['', '/'], true)
            || strpos($host, '.') === false || filter_var($host, FILTER_VALIDATE_IP)
            || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            throw new RuntimeException('Укажите домен Telegram без порта, пути и параметров.');
        }
        return $host;
    }

    public static function channel(string $value): string
    {
        $value = preg_replace('~^https?://[^/]+/(?:s/)?~i', '', trim($value));
        $value = trim($value, '@/');
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]{3,31}$/D', $value)) {
            throw new RuntimeException('Укажите публичный канал, например @example_channel.');
        }
        return strtolower($value);
    }

    public static function isImageUrl(string $url, string $mirrorBase = ''): bool
    {
        if ($mirrorBase !== '' && preg_match('~^' . preg_quote(self::mirrorBase($mirrorBase), '~') . '/media/[a-f0-9]{64}\.(?:jpg|jpeg|png|webp)$~D', $url)) return true;
        if ($mirrorBase !== '') return false;
        $parts = parse_url($url);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['fragment']) || (isset($parts['port']) && $parts['port'] !== 443)) return false;
        return strlen($url) <= 4096
            && (bool)preg_match('/^(?:cdn\d*\.)?(?:telesco\.pe|telegram-cdn\.org)$/Di', $parts['host'] ?? '');
    }

    public static function http(string $url, int $maxBytes, string $domain, string $mirrorBase = ''): string
    {
        if (!function_exists('curl_init')) throw new RuntimeException('Для загрузки требуется расширение PHP cURL.');
        $isPage = (bool)preg_match('~^' . preg_quote('https://' . self::domain($domain), '~') . '/s/[a-zA-Z0-9_]+(?:\?before=\d+)?$~D', $url);
        $isMirror = $mirrorBase !== '' && $url === self::mirrorBase($mirrorBase) . '/feed.html';
        if ($mirrorBase !== '' ? (!$isMirror && !self::isImageUrl($url, $mirrorBase)) : (!$isPage && !self::isImageUrl($url))) throw new RuntimeException('Недопустимый адрес источника Telegram.');
        $body = '';
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; TelegramMirror/1.0)',
            CURLOPT_WRITEFUNCTION => static function ($handle, $chunk) use (&$body, $maxBytes) {
                if (strlen($body) + strlen($chunk) > $maxBytes) return 0;
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $errno = curl_errno($curl);
        $error = curl_error($curl);
        curl_close($curl);
        if ($ok === false || $status !== 200 || $body === '') {
            $host = (string)parse_url($url, PHP_URL_HOST);
            $details = $host . '; HTTP ' . $status;
            if ($errno) {
                // В диагностике оставляем причину cURL, скрывая адреса с подписью и данные авторизации.
                $error = str_replace($url, $host, $error);
                $error = preg_replace('~([a-z][a-z0-9+.-]*://)[^\s/]*@~i', '$1***@', $error);
                $error = preg_replace('/[\r\n]+/', ' ', $error);
                $details .= '; cURL ' . $errno . ': ' . mb_substr($error, 0, 400);
            } elseif ($body === '') {
                $details .= '; пустой ответ';
            }
            throw new RuntimeException('Не удалось загрузить ' . ($isPage ? 'публичную ленту' : 'изображение или обложку')
                . ' Telegram (' . $details . '). Сохранённые публикации оставлены на сайте.');
        }
        return $body;
    }

    private static function hasClass(string $class): string
    {
        return "contains(concat(' ', normalize-space(@class), ' '), ' " . $class . " ')";
    }

    private static function plainText(DOMNode $node): string
    {
        if ($node instanceof DOMText) return $node->nodeValue;
        if (in_array(strtolower($node->nodeName), ['script', 'style'], true)) return '';
        if (strtolower($node->nodeName) === 'br') return "\n";
        if ($node instanceof DOMElement && strtolower($node->nodeName) === 'img') return $node->getAttribute('alt');
        $text = '';
        foreach ($node->childNodes as $child) $text .= self::plainText($child);
        return $text . (in_array(strtolower($node->nodeName), ['p', 'div'], true) ? "\n" : '');
    }

    /** Один узел соответствует посту: Telegram уже объединяет изображения альбома. */
    public static function parse(string $html, string $channel, string $mirrorBase = ''): array
    {
        if (!class_exists('DOMDocument')) throw new RuntimeException('Для чтения ленты требуется расширение PHP DOM.');
        $channel = self::channel($channel);
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try { $loaded = $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING); }
        finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
        if (!$loaded) throw new RuntimeException('Не удалось разобрать публичную ленту Telegram.');
        $xpath = new DOMXPath($dom);
        $posts = [];
        foreach ($xpath->query('//*[@data-post]') as $node) {
            if (!preg_match('~^' . preg_quote($channel, '~') . '/([1-9]\d*)$~iD', $node->getAttribute('data-post'), $match)) continue;
            $id = (int)$match[1];
            $time = $xpath->query('.//time[@datetime]', $node)->item(0);
            $date = $time ? strtotime($time->getAttribute('datetime')) : false;
            if (!$date) throw new RuntimeException('Изменился формат даты в публичной ленте Telegram.');
            $textNode = $xpath->query('.//*[' . self::hasClass('tgme_widget_message_text') . ']', $node)->item(0);
            $text = $textNode ? self::plainText($textNode) : '';
            $text = preg_replace('/[^\S\n]+/u', ' ', str_replace("\xc2\xa0", ' ', $text));
            $text = mb_substr(trim(preg_replace('/\n{3,}/u', "\n\n", $text)), 0, 4096);
            $attachments = [];
            $media = $xpath->query('.//*[' . self::hasClass('tgme_widget_message_photo_wrap') . ' or '
                . self::hasClass('tgme_widget_message_video_thumb') . ' or (self::video and @poster)]', $node);
            foreach ($media as $element) {
                $candidate = $element->getAttribute('poster');
                if (!$candidate && preg_match('~background-image\s*:\s*url\(\s*([\'"]?)(.*?)\1\s*\)~is', $element->getAttribute('style'), $image)) {
                    $candidate = html_entity_decode(trim($image[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
                if (strpos($candidate, '//') === 0) $candidate = 'https:' . $candidate;
                if (!self::isImageUrl($candidate, $mirrorBase)) continue;
                $kind = $element->nodeName === 'video' || strpos($element->getAttribute('class'), 'video_thumb') !== false ? 'video' : 'photo';
                if (!isset($attachments[$candidate])) $attachments[$candidate] = ['source_url' => $candidate, 'image' => '', 'kind' => $kind];
            }
            $posts[$id] = ['id' => $id, 'date' => $date, 'text' => $text,
                'media' => array_values($attachments)];
        }
        if (!$posts) throw new RuntimeException('Публичная лента недоступна, пуста или её разметка изменилась. Проверьте адрес канала. Сохранённые публикации оставлены на сайте.');
        $before = 0;
        foreach ($xpath->query('//a[' . self::hasClass('tme_messages_more') . ']') as $link) {
            $href = $link->getAttribute('href');
            if (preg_match('~^(?:https://[^/?#]+)?/s/' . preg_quote($channel, '~') . '\?before=([1-9]\d*)$~iD', $href, $match)) {
                $before = (int)$match[1];
                break;
            }
        }
        return ['messages' => $posts, 'before' => $before];
    }

    public static function fetch(string $channel, int $limit, string $domain): array
    {
        $channel = self::channel($channel);
        $domain = self::domain($domain);
        $limit = max(4, min(30, $limit));
        $posts = [];
        $before = 0;
        for ($page = 0; $page < 10; ++$page) {
            $html = self::http('https://' . $domain . '/s/' . $channel . ($before ? '?before=' . $before : ''), 4 * 1024 * 1024, $domain);
            $parsed = self::parse($html, $channel);
            $posts += $parsed['messages'];
            $withImage = array_filter($posts, static function ($post) { return count($post['media']) > 0; });
            if (count($withImage) >= $limit || !$parsed['before'] || ($before && $parsed['before'] >= $before)) break;
            $before = $parsed['before'];
        }
        return $posts;
    }


    /** Адрес корня зеркала GitHub Pages; произвольные сетевые адреса не принимаются. */
    public static function mirrorBase(string $value): string
    {
        $value = rtrim(trim($value), '/');
        if (!preg_match('~^https://[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\\.github\\.io(?:/[a-zA-Z0-9_.-]+)?$~D', $value)
            || in_array(basename($value), ['.', '..'], true)) {
            throw new RuntimeException('Укажите HTTPS-адрес корня зеркала GitHub Pages без параметров.');
        }
        return $value;
    }

    public static function fetchMirror(string $base, string $channel): array
    {
        $base = self::mirrorBase($base);
        $html = self::http($base . '/feed.html', 8 * 1024 * 1024, 't.me', $base);
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try { $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING); }
        finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
        $xpath = new DOMXPath($dom);
        $source = $xpath->query('//meta[@name="telegram-channel"]')->item(0);
        $version = $xpath->query('//meta[@name="telegram-mirror-version"]')->item(0);
        if (!$source || strcasecmp($source->getAttribute('content'), self::channel($channel)) !== 0
            || !$version || $version->getAttribute('content') !== '1') {
            throw new RuntimeException('Зеркало содержит другой канал или имеет неизвестный формат.');
        }
        $posts = self::parse($html, $channel, $base)['messages'];
        if (!array_filter($posts, static function ($post) { return count($post['media']) > 0; })) {
            throw new RuntimeException('В зеркале нет доступных изображений. Сохранённая лента оставлена на сайте.');
        }
        return $posts;
    }
}
