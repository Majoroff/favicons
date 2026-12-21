<?php
/**
 * @copyright   Copyright (C) 2026 joomla.center. All rights reserved.
 * @license     GNU General Public License version 2 or later
 */

namespace JoomlaCenter\Plugin\System\Favicons\Service;

use DOMDocument;
use enshrined\svgSanitize\Sanitizer;
use GdImage;
use Joomla\CMS\Language\Text;
use RuntimeException;

defined('_JEXEC') or die();

final class IconImage
{
    public const ICO_SIZES = [16, 32, 48];

    public function __construct(private bool $autoFit, private string $background, private bool $maskablePadding)
    {
    }

    public function png(string $bytes, int $size, string $kind): string
    {
        $info = @getimagesizefromstring($bytes);
        $ready = $info && $info[2] === IMAGETYPE_PNG && $info[0] === $size
            && $info[1] === $size && $this->isStaticPng($bytes);

        if ($ready && (!$this->autoFit || !in_array($kind, ['apple', 'maskable'], true))) {
            return $bytes;
        }

        if (!$this->autoFit) {
            throw new RuntimeException(Text::sprintf('PLG_SYSTEM_FAVICONS_ERROR_PNG', $size));
        }

        return $this->renderPng($this->decodeRaster($bytes, $info), $size, $kind);
    }

    public function ico(string $bytes): string
    {
        $frames = $this->icoFrames($bytes);

        if (isset($frames[16], $frames[32])) {
            return $bytes;
        }

        if (!$this->autoFit) {
            throw new RuntimeException(Text::_('PLG_SYSTEM_FAVICONS_ERROR_ICO'));
        }

        if ($frames !== []) {
            // Use the largest decodable PNG frame as the source for missing sizes.
            krsort($frames, SORT_NUMERIC);
            $pngFrames = array_filter($frames, static fn (string $frame): bool => str_starts_with($frame, "\x89PNG\r\n\x1a\n"));
            $bytes = reset($pngFrames);

            if ($bytes === false) {
                throw new RuntimeException(Text::_('PLG_SYSTEM_FAVICONS_ERROR_ICO_SOURCE'));
            }
        }

        $image = $this->decodeRaster($bytes, @getimagesizefromstring($bytes));
        $header = pack('vvv', 0, 1, count(self::ICO_SIZES));
        $offset = strlen($header) + count(self::ICO_SIZES) * 16;
        $directory = '';
        $payload = '';

        foreach (self::ICO_SIZES as $size) {
            $frame = $this->renderPng($image, $size, 'png');
            $directory .= pack('CCCCvvVV', $size, $size, 0, 0, 1, 32, strlen($frame), $offset);
            $offset += strlen($frame);
            $payload .= $frame;
        }

        return $header . $directory . $payload;
    }

    public function svg(string $bytes): string
    {
        $document = new DOMDocument();

        if (!@$document->loadXML($bytes, LIBXML_NONET) || $document->doctype !== null
            || $document->documentElement?->localName !== 'svg'
            || $document->documentElement->namespaceURI !== 'http://www.w3.org/2000/svg') {
            throw new RuntimeException(Text::_('PLG_SYSTEM_FAVICONS_ERROR_SVG'));
        }

        // Use the same SVG sanitizer Joomla uses for media uploads.
        $sanitizer = new Sanitizer();
        $sanitizer->removeRemoteReferences(true);
        $clean = $sanitizer->sanitize($document->saveXML($document->documentElement));

        if (!$clean || !@$document->loadXML($clean, LIBXML_NONET)) {
            throw new RuntimeException(Text::_('PLG_SYSTEM_FAVICONS_ERROR_SVG'));
        }

        $root = $document->documentElement;
        $box = preg_split('/[\s,]+/', trim($root->getAttribute('viewBox')));
        $width = preg_replace('/px$/i', '', trim($root->getAttribute('width')));
        $height = preg_replace('/px$/i', '', trim($root->getAttribute('height')));

        if ($box === ['']) {
            $box = [0, 0, $width, $height];
        }

        if (count($box) !== 4 || count(array_filter($box, 'is_numeric')) !== 4) {
            throw new RuntimeException(Text::_('PLG_SYSTEM_FAVICONS_ERROR_SVG_DIMENSIONS'));
        }

        [$x, $y, $boxWidth, $boxHeight] = array_map('floatval', $box);
        $hasDimensions = is_numeric($width) && is_numeric($height);
        $valid = max(abs($x), abs($y), $boxWidth, $boxHeight) <= 10000000
            && min($boxWidth, $boxHeight) >= 0.000001;
        $square = $boxWidth === $boxHeight && (!$hasDimensions || (float) $width === (float) $height);

        if (!$valid || (!$this->autoFit && !$square)) {
            throw new RuntimeException(Text::_('PLG_SYSTEM_FAVICONS_ERROR_SVG_DIMENSIONS'));
        }

        if ($this->autoFit) {
            $side = max($boxWidth, $boxHeight);
            $left = $x - ($side - $boxWidth) / 2;
            $top = $y - ($side - $boxHeight) / 2;
            $root->setAttribute('viewBox', sprintf('%.9F %.9F %.9F %.9F', $left, $top, $side, $side));
            $root->removeAttribute('width');
            $root->removeAttribute('height');
            $root->removeAttribute('preserveAspectRatio');
        }

        return $document->saveXML($root);
    }

    private function icoFrames(string $bytes): array
    {
        if (!str_starts_with($bytes, "\0\0\1\0") || strlen($bytes) < 6) {
            return [];
        }

        $count = unpack('v', $bytes, 4)[1];
        $headerSize = 6 + 16 * $count;

        if ($count > 64 || strlen($bytes) < $headerSize) {
            return [];
        }

        $frames = [];

        for ($index = 0; $index < $count; $index++) {
            $entry = unpack('Cwidth/Cheight/Ccolors/Creserved/vplanes/vbits/Vlength/Voffset', $bytes, 6 + $index * 16);
            $size = $entry['width'] ?: 256;

            if ($entry['height'] !== $entry['width'] || $entry['length'] < 12 || $entry['offset'] < $headerSize
                || $entry['offset'] + $entry['length'] > strlen($bytes)) {
                continue;
            }

            $frame = substr($bytes, $entry['offset'], $entry['length']);

            if (str_starts_with($frame, "\x89PNG\r\n\x1a\n")) {
                $info = @getimagesizefromstring($frame);
                $valid = $info && $info[0] === $size && $info[1] === $size && $this->isStaticPng($frame);
            } else {
                $header = unpack('Vlength/Vwidth/Vheight', $frame);
                $valid = $header['length'] === 40 && strlen($frame) > 40
                    && $header['width'] === $size && $header['height'] === $size * 2;
            }

            if ($valid) {
                $frames[$size] = $frame;
            }
        }

        return $frames;
    }

    private function isStaticPng(string $bytes): bool
    {
        $length = strlen($bytes);
        $containsImage = false;

        for ($offset = 8; $offset + 12 <= $length; $offset = $next) {
            $size = unpack('N', $bytes, $offset)[1];
            $next = $offset + 12 + $size;
            $type = substr($bytes, $offset + 4, 4);

            if ($next > $length || $type === 'acTL') {
                return false;
            }

            if ($type === 'IEND') {
                return $containsImage && $size === 0 && $next === $length;
            }

            $containsImage = $containsImage || $type === 'IDAT';
        }

        return false;
    }

    private function decodeRaster(string $bytes, array|false $info): GdImage
    {
        if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP, IMAGETYPE_GIF, IMAGETYPE_BMP, IMAGETYPE_AVIF], true)) {
            throw new RuntimeException(Text::_('PLG_SYSTEM_FAVICONS_ERROR_RASTER'));
        }

        if ($info[0] > 4096 || $info[1] > 4096 || $info[0] * $info[1] > 8000000) {
            throw new RuntimeException(Text::_('PLG_SYSTEM_FAVICONS_ERROR_LIMIT'));
        }

        if (!extension_loaded('gd')) {
            throw new RuntimeException(Text::_('PLG_SYSTEM_FAVICONS_ERROR_GD'));
        }

        $image = @imagecreatefromstring($bytes);

        if (!$image) {
            throw new RuntimeException(Text::_('PLG_SYSTEM_FAVICONS_ERROR_DECODE'));
        }

        return $image;
    }

    private function renderPng(GdImage $source, int $size, string $kind): string
    {
        $canvas = imagecreatetruecolor($size, $size);
        $opaque = in_array($kind, ['apple', 'maskable'], true);
        $color = sscanf($this->background, '#%2x%2x%2x');
        $fill = $opaque ? imagecolorallocate($canvas, ...$color) : imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagealphablending($canvas, false);
        imagefill($canvas, 0, 0, $fill);
        imagesavealpha($canvas, !$opaque);
        imagealphablending($canvas, $opaque);

        $width = imagesx($source);
        $height = imagesy($source);
        // The entire source fits inside the maskable safe circle (radius 40%).
        $scale = $kind === 'maskable' && $this->maskablePadding
            ? $size * 0.78 / hypot($width, $height)
            : $size / max($width, $height);
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));
        imagecopyresampled(
            $canvas, $source,
            intdiv($size - $targetWidth, 2), intdiv($size - $targetHeight, 2),
            0, 0, $targetWidth, $targetHeight, $width, $height
        );

        ob_start();
        $written = imagepng($canvas);
        $bytes = ob_get_clean();

        if (!$written || !$bytes) {
            throw new RuntimeException(Text::_('PLG_SYSTEM_FAVICONS_ERROR_DECODE'));
        }

        return $bytes;
    }
}
