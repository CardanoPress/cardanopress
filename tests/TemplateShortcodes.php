<?php

/**
 * @package ThemePlate
 */

namespace Tests;

use CardanoPress\Interfaces\TemplatesInterface;
use CardanoPress\Traits\HasTemplateShortcodes;

class TemplateShortcodes
{
    use HasTemplateShortcodes;

    public function __construct(TemplatesInterface $templates)
    {
        $this->setTemplates($templates);
    }
}
