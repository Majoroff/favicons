<?php
/**
 * @copyright   (C) 2026 joomla.center. All rights reserved.
 * @license     GNU General Public License version 2 or later
 */

namespace JoomlaCenter\Plugin\System\Favicons\Field;

use Joomla\CMS\Form\Field\RadioField;

defined('_JEXEC') or die();

final class IconenabledField extends RadioField
{
    protected $type = 'Iconenabled';

    protected function getLayoutData()
    {
        $data = parent::getLayoutData();

        // Existing configurations have an image path but may lack an explicit switch value.
        if ($data['value'] === '') {
            $source = $this->form->getValue((string) $this->element['source'], $this->group, '');
            $data['value'] = $source === '' ? '0' : '1';
        }

        return $data;
    }
}
