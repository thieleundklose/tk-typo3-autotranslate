<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Service;

use ThieleUndKlose\Autotranslate\Domain\Repository\TerminologyRepository;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Type\Bitmask\Permission;

final class GlossaryPermissions
{
    public const PUBLISH = 'autotranslateGlossary:publish';
    public const SYNCHRONIZE = 'autotranslateGlossary:synchronize';

    public static function allows(BackendUserAuthentication $user, string $permission): bool
    {
        return $user->isAdmin() || $user->check('custom_options', $permission);
    }

    public static function canManage(BackendUserAuthentication $user, array $glossary): bool
    {
        return $user->isAdmin() || ($user->check('tables_select', TerminologyRepository::GLOSSARY)
            && $user->check('tables_select', TerminologyRepository::ENTRY)
            && $user->check('tables_modify', TerminologyRepository::GLOSSARY)
            && self::canWritePage($user, (int)$glossary['pid']));
    }

    public static function canReadPage(BackendUserAuthentication $user, int $pageId): bool
    {
        return $user->isAdmin() || (bool)BackendUtility::readPageAccess($pageId, $user->getPagePermsClause(Permission::PAGE_SHOW));
    }

    public static function canWritePage(BackendUserAuthentication $user, int $pageId): bool
    {
        return $user->isAdmin() || (bool)BackendUtility::readPageAccess(
            $pageId, $user->getPagePermsClause(Permission::PAGE_SHOW | Permission::CONTENT_EDIT)
        );
    }
}
