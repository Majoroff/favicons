<?php
/**
 * @copyright   Copyright (C) 2026 joomla.center. All rights reserved.
 * @license     GNU General Public License version 2 or later
 */

namespace JoomlaCenter\Plugin\System\Favicons\Service;

defined('_JEXEC') or die();

final class IconMarkup
{
    // Tags inside these elements or comments are not active head links.
    private const IGNORED = <<<'REGEX'
        <!--.*?-->(*SKIP)(*F)|<(script|style|title|noscript|template)\b(?:[^>"']|"[^"]*"|'[^']*')*>.*?</\1\s*>(*SKIP)(*F)
        REGEX;

    public function apply(string $html, array $paths, bool $disableOtherIcons): string
    {
        $hasFavicon = isset($paths['ico']) || isset($paths['png']) || isset($paths['svg']) || isset($paths['apple']);
        $replaceIcons = $disableOtherIcons && $hasFavicon;

        if (!$hasFavicon && !isset($paths['manifest'])) {
            return $html;
        }

        $opening = <<<'REGEX'
            ~\A(?:\xEF\xBB\xBF)?(?:\s++|<!--.*?-->|<!doctype[^>]*>|<html\b(?:[^>"']|"[^"]*"|'[^']*')*>)*<head\b(?:[^>"']|"[^"]*"|'[^']*')*>~is
            REGEX;

        if (!preg_match($opening, $html, $start)) {
            return $html;
        }

        $headStart = strlen($start[0]);

        if (!preg_match('~' . self::IGNORED . '|</head\s*>~is', $html, $end, PREG_OFFSET_CAPTURE, $headStart)) {
            return $html;
        }

        $headEnd = $end[0][1];
        $head = substr($html, $headStart, $headEnd - $headStart);
        $hasManifest = false;
        $linkPattern = <<<'REGEX'
            |<link\b(?<attributes>(?:[^<>"']|"[^"]*"|'[^']*')*)>
            REGEX;

        $head = preg_replace_callback(
            '~' . self::IGNORED . $linkPattern . '~is',
            function (array $match) use ($replaceIcons, &$hasManifest): string {
                $relations = $this->relations($match['attributes']);
                $hasManifest = $hasManifest || in_array('manifest', $relations, true);

                if ($replaceIcons && array_intersect(['icon', 'mask-icon', 'apple-touch-icon', 'apple-touch-icon-precomposed'], $relations) !== []) {
                    return '';
                }

                return $match[0];
            },
            $head
        );

        if ($head === null) {
            return $html;
        }

        $attributes = [
            'ico'      => 'rel="icon" type="image/vnd.microsoft.icon"',
            'png'      => 'rel="icon" type="image/png" sizes="120x120"',
            'svg'      => 'rel="icon" type="image/svg+xml" sizes="any"',
            'apple'    => 'rel="apple-touch-icon" sizes="180x180"',
            'manifest' => 'rel="manifest"',
        ];

        if ($hasManifest) {
            unset($attributes['manifest']);
        }

        foreach ($attributes as $role => $linkAttributes) {
            if (isset($paths[$role])) {
                $href = htmlspecialchars($paths[$role], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $head .= '    <link ' . $linkAttributes . ' href="' . $href . '">' . "\n";
            }
        }

        return substr($html, 0, $headStart) . $head . substr($html, $headEnd);
    }

    private function relations(string $attributes): array
    {
        $pattern = <<<'REGEX'
            ~([^\s"'<>/=]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s"'=<>]+)))?~
            REGEX;
        preg_match_all($pattern, $attributes, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

        foreach ($matches as [$match, $name, $doubleQuoted, $singleQuoted, $unquoted]) {
            if (strtolower($name) === 'rel') {
                $value = strtolower(html_entity_decode($doubleQuoted ?? $singleQuoted ?? $unquoted ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8'));

                return preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY);
            }
        }

        return [];
    }
}
