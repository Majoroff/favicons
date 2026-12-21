<?php
/**
 * @copyright   Copyright (C) 2026 joomla.center. All rights reserved.
 * @license     GNU General Public License version 2 or later
 */

use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\DispatcherInterface;
use JoomlaCenter\Plugin\System\Favicons\Extension\Favicons;

defined('_JEXEC') or die();

return new class implements ServiceProviderInterface {
    public function register(Container $container): void
    {
        $container->set(PluginInterface::class, static function (Container $container): PluginInterface {
            $plugin = new Favicons(
                $container->get(DispatcherInterface::class),
                (array) PluginHelper::getPlugin('system', 'favicons')
            );
            $plugin->setApplication(Factory::getApplication());

            return $plugin;
        });
    }
};
