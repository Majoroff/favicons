<?php
/**
 * @copyright   Copyright (C) 2026 joomla.center. All rights reserved.
 * @license     GNU General Public License version 2 or later
 */

namespace JoomlaCenter\Plugin\System\Favicons\Field;

use Joomla\CMS\Event\Model\AfterSaveEvent;
use Joomla\CMS\Event\Model\BeforeSaveEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Field\HiddenField;
use Joomla\CMS\Language\Text;
use Joomla\Event\Priority;
use Joomla\Registry\Registry;
use JoomlaCenter\Plugin\System\Favicons\Service\IconAssets;
use RuntimeException;
use Throwable;
use WeakMap;

defined('_JEXEC') or die();

final class PreparediconsField extends HiddenField
{
    protected $type = 'Preparedicons';

    // Joomla loads separate field objects for validation and post-processing.
    private static ?WeakMap $prepared = null;

    public function validate($value, $group = null, ?Registry $input = null)
    {
        self::$prepared ??= new WeakMap();
        $params = new Registry($input?->get($group ?: 'params', []) ?? []);

        try {
            $siteName = (string) Factory::getApplication()->get('sitename');
            [$files, $assets] = (new IconAssets())->prepare($params, $siteName);
            self::$prepared[$this->form] = [$files, json_encode($assets, JSON_THROW_ON_ERROR)];
        } catch (RuntimeException $error) {
            return $error;
        } catch (Throwable) {
            return new RuntimeException(Text::_('PLG_SYSTEM_FAVICONS_ERROR_PREPARE'));
        }

        return true;
    }

    public function postProcess($value, $group = null, ?Registry $input = null)
    {
        [$files, $prepared] = self::$prepared[$this->form] ?? [[], '[]'];
        if (!$files) {
            return $prepared;
        }

        // Tie publication to Joomla's save even when the plugin itself is disabled.
        $dispatcher = Factory::getApplication()->getDispatcher();
        $dispatcher->addListener('onExtensionBeforeSave', static function (BeforeSaveEvent $event) use ($dispatcher, $files, $prepared): void {
            if ($event->getContext() !== 'com_plugins.plugin' || in_array(false, $event->getArgument('result', []), true)) {
                return;
            }

            $item = $event->getItem();
            if ($item->folder !== 'system' || $item->element !== 'favicons'
                || (new Registry($item->params))->get('prepared') !== $prepared) {
                return;
            }

            $finish = (new IconAssets())->publish($files);
            register_shutdown_function($finish, false);
            $dispatcher->addListener('onExtensionAfterSave', static function (AfterSaveEvent $event) use ($item, $finish): void {
                if ($event->getItem() === $item) {
                    $finish(true);
                }
            }, Priority::MAX);
        }, Priority::MIN);

        return $prepared;
    }
}
