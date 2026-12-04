<?php

require_once __DIR__ . '/public_feed.php';

/** Сохраняет разметку публичных постов и копии изображений для статического зеркала. */
final class TelegramMirror
{
    public static function build(string $channel, string $domain, string $base, string $output, int $limit = 12, ?callable $http = null): array
    {
        $channel = TelegramPublicFeed::channel($channel);
        $domain = TelegramPublicFeed::domain($domain);
        $base = TelegramPublicFeed::mirrorBase($base);
        $limit = max(1, min(12, $limit));
        $http = $http ?? static function ($url, $max) use ($domain) { return TelegramPublicFeed::http($url, $max, $domain); };
        if (is_dir($output)) throw new RuntimeException('Каталог результата уже существует: укажите новый каталог.');
        if (!mkdir($output . '/media', 0755, true)) throw new RuntimeException('Не удалось создать каталог зеркала.');
        $result = new DOMDocument('1.0', 'UTF-8');
        $result->loadHTML('<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>Telegram mirror</title></head><body></body></html>');
        $head = $result->getElementsByTagName('head')->item(0);
        foreach (['telegram-mirror-version' => '1', 'telegram-channel' => $channel, 'telegram-collected-at' => gmdate('c')] as $name => $value) {
            $meta = $result->createElement('meta');
            $meta->setAttribute('name', $name); $meta->setAttribute('content', $value); $head->appendChild($meta);
        }
        $csp = $result->createElement('meta');
        $csp->setAttribute('http-equiv', 'Content-Security-Policy');
        $csp->setAttribute('content', "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'");
        $head->appendChild($csp);
        $bodyNode = $result->getElementsByTagName('body')->item(0);
        $seen = []; $assets = []; $sources = []; $before = 0; $images = 0; $expectedImages = 0;
        for ($page = 0; $page < 10; ++$page) {
            $html = $http('https://' . $domain . '/s/' . $channel . ($before ? '?before=' . $before : ''), 4194304);
            $parsed = TelegramPublicFeed::parse($html, $channel);
            $dom = new DOMDocument();
            $previous = libxml_use_internal_errors(true);
            try { $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING); }
            finally { libxml_clear_errors(); libxml_use_internal_errors($previous); }
            $xpath = new DOMXPath($dom);
            $nodes = iterator_to_array($xpath->query('//*[@data-post]'));
            // На странице Telegram посты идут от старых к новым: сначала выбираем последние.
            usort($nodes, static function ($a, $b) {
                return (int)basename($b->getAttribute('data-post')) <=> (int)basename($a->getAttribute('data-post'));
            });
            foreach ($nodes as $node) {
                if (!preg_match('~^' . preg_quote($channel, '~') . '/([1-9]\d*)$~iD', $node->getAttribute('data-post'), $match)) continue;
                $id = (int)$match[1];
                if (isset($seen[$id])) continue;
                if (count($seen) >= $limit) break;
                $seen[$id] = true;
                $media = $parsed['messages'][$id]['media'];
                $replacements = [];
                foreach ($media as $item) {
                    $url = $item['source_url'];
                    if (!isset($sources[$url])) {
                        $image = $http($url, 6291456);
                        $info = @getimagesizefromstring($image);
                        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
                            || $info[0] > 12000 || $info[1] > 12000 || $info[0] * $info[1] > 60000000) {
                            throw new RuntimeException('Получено неподдерживаемое изображение.');
                        }
                        $relative = 'media/' . hash('sha256', $image) . image_type_to_extension($info[2]);
                        if (!isset($assets[$relative]) && file_put_contents($output . '/' . $relative, $image) !== strlen($image)) throw new RuntimeException('Не удалось сохранить изображение.');
                        $assets[$relative] = true;
                        $sources[$url] = $base . '/' . $relative;
                    }
                    $replacements[$url] = $sources[$url];
                    if (++$images > 300) throw new RuntimeException('Превышен лимит 300 изображений.');
                }
                $expectedImages += count(array_unique($replacements));
                // Сохраняем исходные узлы постов, меняя только адреса медиа и убирая исполняемые элементы.
                $copy = $result->importNode($node, true);
                $nodes = [$copy];
                foreach ($copy->getElementsByTagName('*') as $element) $nodes[] = $element;
                foreach (array_reverse($nodes) as $element) {
                    if (in_array(strtolower($element->nodeName), ['script', 'iframe', 'object', 'embed', 'link', 'style', 'source'], true)) {
                        if ($element->parentNode) $element->parentNode->removeChild($element);
                        continue;
                    }
                    $attributes = [];
                    foreach ($element->attributes as $attribute) $attributes[$attribute->name] = $attribute->value;
                    foreach ($attributes as $name => $value) {
                        if (stripos($name, 'on') === 0 || in_array($name, ['srcset', 'autoplay'], true)
                            || ($name === 'src' && strtolower($element->nodeName) === 'video')) {
                            $element->removeAttribute($name); continue;
                        }
                        if (in_array($name, ['style', 'poster', 'src'], true)) {
                            // Встречаются и адреса CDN без схемы.
                            foreach ($replacements as $source => $target) $value = str_replace([$source, substr($source, 6)], $target, $value);
                            $element->setAttribute($name, $value);
                        }
                    }
                }
                $bodyNode->appendChild($copy);
            }
            if (count($seen) >= $limit || !$parsed['before'] || ($before && $parsed['before'] >= $before)) break;
            $before = $parsed['before'];
        }
        if (!$images) throw new RuntimeException('Нет изображений для публикации зеркала.');
        $html = $result->saveHTML();
        // Повторно проверяем сохранённую разметку тем же парсером, который использует сайт.
        $check = TelegramPublicFeed::parse($html, $channel, $base);
        $checkedImages = array_sum(array_map(static function ($post) { return count($post['media']); }, $check['messages']));
        if ($checkedImages !== $expectedImages) throw new RuntimeException('При сохранении разметки потеряны изображения.');
        if (strlen($html) > 8388608 || file_put_contents($output . '/feed.html', $html) !== strlen($html)) throw new RuntimeException('Не удалось сохранить HTML ленты.');
        file_put_contents($output . '/index.html', '<!doctype html><meta charset="utf-8"><meta name="robots" content="noindex"><title>Telegram mirror</title><a href="feed.html">HTML feed</a>');
        file_put_contents($output . '/.nojekyll', '');
        return ['posts' => count($seen), 'images' => $checkedImages, 'files' => count($assets)];
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        foreach (['curl', 'dom', 'mbstring'] as $extension) if (!extension_loaded($extension)) throw new RuntimeException('Не установлено расширение PHP: ' . $extension);
        $channel = (string)getenv('TG_CHANNEL');
        $domain = (string)(getenv('TG_DOMAIN') ?: 't.me');
        $base = (string)getenv('MIRROR_BASE_URL');
        $output = $argv[1] ?? (__DIR__ . '/public');
        $limit = (int)(getenv('TG_LIMIT') ?: 12);
        echo 'Зеркало подготовлено: ' . json_encode(TelegramMirror::build($channel, $domain, $base, $output, $limit), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
    } catch (Throwable $e) {
        fwrite(STDERR, ($e instanceof RuntimeException ? $e->getMessage() : 'Внутренняя ошибка сборщика.') . PHP_EOL);
        exit(1);
    }
}
