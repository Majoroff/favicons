<?php
/**
 * @copyright   Copyright (C) 2026 joomla.center. All rights reserved.
 * @license     GNU General Public License version 2 or later
 */

namespace JoomlaCenter\Plugin\System\Favicons\Extension;

use Joomla\CMS\Document\HtmlDocument;
use Joomla\CMS\Event\Application\AfterRenderEvent;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Uri\Uri;
use Joomla\Event\Priority;
use Joomla\Event\SubscriberInterface;
use JoomlaCenter\Plugin\System\Favicons\Service\IconAssets;
use JoomlaCenter\Plugin\System\Favicons\Service\IconMarkup;

defined('_JEXEC') or die();

final class Favicons extends CMSPlugin implements SubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        // Run after normal render listeners and before Joomla's page cache.
        return ['onAfterRender' => ['onAfterRender', Priority::BELOW_NORMAL]];
    }

    public function onAfterRender(AfterRenderEvent $event): void
    {
        $app = $event->getApplication();

        if (!$app->isClient('site') || !$app->getDocument() instanceof HtmlDocument) {
            return;
        }

        $prepared = json_decode((string) $this->params->get('prepared', '[]'), true);

        if (!is_array($prepared) || $prepared === []) {
            return;
        }

        $paths = [];
        $flat = ($prepared['layout'] ?? null) === 'flat';

        foreach (IconAssets::FILES as $role => [$filename]) {
            $hash = $prepared[$role] ?? '';

            if (is_string($hash) && preg_match('/\A[a-f0-9]{64}\z/', $hash)) {
                $directory = $flat ? IconAssets::DIRECTORY : IconAssets::LEGACY_DIRECTORY . $hash . '/';

                if (is_file(JPATH_ROOT . $directory . $filename)) {
                    $name = $flat ? IconAssets::versionedName($filename, $hash) : $filename;
                    $paths[$role] = Uri::root(true) . $directory . $name;
                }
            }
        }

        if (!isset($paths['pwa192'], $paths['pwa512'])) {
            unset($paths['manifest']);
        }

        $body = $app->getBody();
        $disableOtherIcons = (int) $this->params->get('disable_other_icons', 1) === 1;
        $html = (new IconMarkup())->apply($body, $paths, $disableOtherIcons);

        if ($html !== $body) {
            $app->setBody($html);
        }
    }
}
