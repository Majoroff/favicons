<?php
/**
 * @copyright   Copyright (C) 2026 joomla.center. All rights reserved.
 * @license     GNU General Public License version 2 or later
 */

namespace JoomlaCenter\Plugin\System\Favicons\Service;

use Joomla\CMS\Helper\MediaHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Registry\Registry;
use RuntimeException;

defined('_JEXEC') or die();

final class IconAssets
{
    public const DIRECTORY = '/media/plg_system_favicons/';
    public const LEGACY_DIRECTORY = self::DIRECTORY . 'generated/';

    public const FILES = [
        'ico'      => ['favicon.ico', 0],
        'png'      => ['favicon.png', 120],
        'svg'      => ['favicon.svg', 0],
        'apple'    => ['apple-touch-icon.png', 180],
        'pwa192'   => ['pwa-192.png', 192],
        'pwa512'   => ['pwa-512.png', 512],
        'maskable' => ['pwa-maskable-512.png', 512],
        'manifest' => ['site.webmanifest', 0],
    ];

    public function prepare(Registry $params, string $siteName): array
    {
        $autoFit = (int) $params->get('auto_fit') === 1;
        $background = (string) $params->get('background', '#ffffff');

        if ($autoFit && !preg_match('/\A#[a-f0-9]{6}\z/i', $background)) {
            throw new RuntimeException(Text::_('PLG_SYSTEM_FAVICONS_ERROR_BACKGROUND'));
        }

        $image = new IconImage($autoFit, $background, (int) $params->get('maskable_padding', 1) === 1);
        $assets = [];
        $files = [];

        foreach (self::FILES as $role => [$name, $size]) {
            if ($role === 'manifest' || (int) $params->get($role . '_enabled', 1) !== 1) {
                continue;
            }

            $source = $params->get($role, '');
            if ($source === '') {
                continue;
            }

            try {
                $bytes = $this->readSource($source);
                $output = match ($role) {
                    'svg' => $image->svg($bytes),
                    'ico' => $image->ico($bytes),
                    default => $image->png($bytes, $size, $role),
                };
                $files[$name] = $output;
                $assets[$role] = hash('sha256', $output);
            } catch (RuntimeException $error) {
                $label = Text::_('PLG_SYSTEM_FAVICONS_' . strtoupper($role));

                throw new RuntimeException(Text::sprintf('PLG_SYSTEM_FAVICONS_ERROR_FIELD', $label, $error->getMessage()), 0, $error);
            }
        }

        if (isset($assets['pwa192'], $assets['pwa512'])) {
            $manifest = $this->manifest($assets, $siteName);
            $files[self::FILES['manifest'][0]] = $manifest;
            $assets['manifest'] = hash('sha256', $manifest);
        }

        return [$files, $assets ? ['layout' => 'flat'] + $assets : []];
    }

    public static function versionedName(string $filename, string $hash): string
    {
        return $filename . '?v=' . substr($hash, 0, 10);
    }

    private function readSource(mixed $source): string
    {
        if (!is_string($source) || preg_match('~#joomlaImage://(?!local-)~i', $source)) {
            throw new RuntimeException(Text::_('PLG_SYSTEM_FAVICONS_ERROR_SOURCE'));
        }

        $relative = ltrim(rawurldecode(MediaHelper::getCleanMediaFieldValue($source)), '/');

        if ($relative === '' || preg_match('~[\x00-\x1f:\\\\?#]|(?:^|/)\.{1,2}(?:/|$)~', $relative)) {
            throw new RuntimeException(Text::_('PLG_SYSTEM_FAVICONS_ERROR_SOURCE'));
        }

        $root = realpath(JPATH_ROOT);
        $file = realpath(JPATH_ROOT . '/' . $relative);

        if (!$root || !$file || !str_starts_with($file, $root . DIRECTORY_SEPARATOR)
            || !is_file($file) || !$this->isInLocalMedia($file)) {
            throw new RuntimeException(Text::_('PLG_SYSTEM_FAVICONS_ERROR_SOURCE'));
        }

        // A bounded read also covers a source replaced between selection and processing.
        $bytes = @file_get_contents($file, false, null, 0, 8388609);

        if (!$bytes || strlen($bytes) > 8388608) {
            throw new RuntimeException(Text::_('PLG_SYSTEM_FAVICONS_ERROR_FILE_SIZE'));
        }

        return $bytes;
    }

    private function isInLocalMedia(string $file): bool
    {
        $plugin = PluginHelper::getPlugin('filesystem', 'local');
        $settings = new Registry($plugin->params ?? '');
        $directories = $settings->get('directories', [(object) ['directory' => 'images'], (object) ['directory' => 'files']]);

        foreach ((array) $directories as $adapter) {
            $folder = trim((string) (((array) $adapter)['directory'] ?? ''), '/\\');
            $path = $folder === '' ? false : realpath(JPATH_ROOT . '/' . $folder);

            if ($path && str_starts_with($file, $path . DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }

    private function manifest(array $assets, string $siteName): string
    {
        $icons = [];

        foreach (['pwa192', 'pwa512', 'maskable'] as $role) {
            if (!isset($assets[$role])) {
                continue;
            }

            [$file, $size] = self::FILES[$role];
            $icons[] = [
                'src' => self::versionedName($file, $assets[$role]),
                'type' => 'image/png',
                'sizes' => $size . 'x' . $size,
                'purpose' => $role === 'maskable' ? 'maskable' : 'any',
            ];
        }

        return json_encode([
            'name' => $siteName,
            'start_url' => '../../',
            'scope' => '../../',
            'display' => 'standalone',
            'icons' => $icons,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    public function publish(array $files): \Closure
    {
        $directory = JPATH_ROOT . self::DIRECTORY;
        $error = Text::_('PLG_SYSTEM_FAVICONS_ERROR_WRITE');

        if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new RuntimeException($error);
        }

        $lock = @fopen($directory . '.publish.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new RuntimeException($error);
        }

        $staged = [];
        $backups = [];
        $published = [];
        $finish = static function (bool $commit) use (&$staged, &$backups, &$published, $lock): void {
            if (!is_resource($lock)) {
                return;
            }

            if (!$commit) {
                foreach (array_reverse($published) as $file) {
                    if (isset($backups[$file])) {
                        if (!@rename($backups[$file], $file)) {
                            // Keep the backup available if the filesystem no longer permits restoration.
                            unset($backups[$file]);
                        }
                    } else {
                        @unlink($file);
                    }
                }
            }

            foreach ([...$staged, ...$backups] as $temporary) {
                @unlink($temporary);
            }
            fclose($lock);
        };

        try {
            foreach ($files as $name => $bytes) {
                $file = $directory . $name;
                clearstatcache(true, $file);
                if (is_link($file) || (file_exists($file) && !is_file($file))) {
                    throw new RuntimeException($error);
                }
                if (is_file($file)) {
                    if (@hash_file('sha256', $file) === hash('sha256', $bytes)) {
                        continue;
                    }
                    $backups[$file] = $directory . '.backup-' . bin2hex(random_bytes(12));
                    if (!@copy($file, $backups[$file])) {
                        throw new RuntimeException($error);
                    }
                }
                $staged[$file] = $directory . '.pending-' . bin2hex(random_bytes(12));
                if (@file_put_contents($staged[$file], $bytes) !== strlen($bytes)) {
                    throw new RuntimeException($error);
                }
                @chmod($staged[$file], 0644);
            }

            // Publish complete files, with the manifest last, after every replacement has been staged.
            foreach ($staged as $file => $temporary) {
                if (!@rename($temporary, $file)) {
                    throw new RuntimeException($error);
                }
                $published[] = $file;
                unset($staged[$file]);
            }
        } catch (\Throwable $exception) {
            $finish(false);
            throw $exception;
        }

        return $finish;
    }
}
