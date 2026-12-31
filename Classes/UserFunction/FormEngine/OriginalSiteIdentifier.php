<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\UserFunction\FormEngine;

use TYPO3\CMS\Backend\Form\AbstractNode;

final class OriginalSiteIdentifier extends AbstractNode
{
    public const FIELD = 'autotranslateOriginalSiteIdentifier';
    public const REVISION_FIELD = 'autotranslateOriginalSiteRevision';

    public function render(): array
    {
        $result = $this->initializeResultArray();
        $identifier = $this->data['customData']['siteIdentifier'] ?? '';
        if ($this->data['command'] === 'edit' && $identifier !== '') {
            $result['html'] = '<input type="hidden" name="' . self::FIELD . '" value="'
                . htmlspecialchars($identifier, ENT_QUOTES, 'UTF-8') . '">'
                . '<input type="hidden" name="' . self::REVISION_FIELD . '" value="'
                . htmlspecialchars($this->data['customData'][self::REVISION_FIELD] ?? '', ENT_QUOTES, 'UTF-8') . '">';
        }
        return $result;
    }
}
