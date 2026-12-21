<?php
/**
 * @copyright   Copyright (C) 2026 joomla.center. All rights reserved.
 * @license     GNU General Public License version 2 or later
 */

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScriptInterface;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Version;

defined('_JEXEC') or die();

return new class implements InstallerScriptInterface {
    private const JED_URL = 'https://extensions.joomla.org/extension/site-management/browsers-a-web-standards/favicons/';

    public function preflight(string $type, InstallerAdapter $adapter): bool
    {
        $version = new Version();

        if ($type === 'uninstall' || ($version->isCompatible('5.4.0') && Version::MAJOR_VERSION <= 6)) {
            return true;
        }

        $app = Factory::getApplication();
        $app->getLanguage()->load('plg_system_favicons.sys', $adapter->getParent()->getPath('source'));
        $app->enqueueMessage(Text::_('PLG_SYSTEM_FAVICONS_JOOMLA_REQUIRED'), 'error');

        return false;
    }

    public function install(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function update(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function uninstall(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function postflight(string $type, InstallerAdapter $adapter): bool
    {
        if ($type !== 'update') {
            return true;
        }

        $app = Factory::getApplication();

        if (!$app->isClient('administrator')) {
            return true;
        }

        $language = $app->getLanguage();
        $source = $adapter->getParent()->getPath('source');

        // Read the new translations from the unpacked archive to avoid stale language cache entries.
        $language->load('plg_system_favicons.sys', $source, 'en-GB', true);
        $language->load('plg_system_favicons.sys', $source, null, true, false);

        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $app->enqueueMessage(
            Text::sprintf(
                'PLG_SYSTEM_FAVICONS_UPDATE_THANKYOU',
                $escape('Favicons'),
                $escape(self::JED_URL),
                $escape(Text::_('PLG_SYSTEM_FAVICONS_UPDATE_PAGE_URL'))
            ),
            'info'
        );

        return true;
    }
};
