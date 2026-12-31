<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\UserFunction\FormEngine;

use TYPO3\CMS\Backend\Form\FormDataProviderInterface;
use TYPO3\CMS\Core\Configuration\SiteConfiguration;
use TYPO3\CMS\Core\Registry;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class SiteConfigurationRevisionData implements FormDataProviderInterface
{
    public function addData(array $result): array
    {
        $identifier = $result['customData']['siteIdentifier'] ?? '';
        if ($result['tableName'] === 'site' && $result['command'] === 'edit' && $identifier !== '') {
            $configuration = GeneralUtility::makeInstance(SiteConfiguration::class)->load($identifier);
            $result['customData'][OriginalSiteIdentifier::REVISION_FIELD] = self::revision($identifier, $configuration);
        }
        return $result;
    }

    public static function invalidate(string $identifier): void
    {
        GeneralUtility::makeInstance(Registry::class)->set('autotranslate.siteRevision', $identifier, bin2hex(random_bytes(16)));
    }

    public static function revision(string $identifier, array $configuration): string
    {
        return hash_hmac(
            'sha256',
            serialize([
                'autotranslate-site-configuration', $identifier, $configuration,
                GeneralUtility::makeInstance(Registry::class)->get('autotranslate.siteRevision', $identifier),
            ]),
            (string)($GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? '')
        );
    }
}
