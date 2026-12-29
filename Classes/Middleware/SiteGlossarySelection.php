<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ThieleUndKlose\Autotranslate\Service\DeepLTerminologyStore;
use ThieleUndKlose\Autotranslate\UserFunction\FormEngine\SiteLanguageGlossaryData;
use TYPO3\CMS\Backend\Configuration\SiteTcaConfiguration;
use TYPO3\CMS\Backend\Routing\Route;
use TYPO3\CMS\Core\Configuration\SiteConfiguration;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Utility\GeneralUtility;

final class SiteGlossarySelection implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $route = $request->getAttribute('route');
        $body = $request->getParsedBody();
        if ($request->getMethod() !== 'POST' || !$route instanceof Route || !is_array($body)) {
            return $handler->handle($request);
        }
        $routeName = $route->getOption('_identifier');
        $legacyAction = $request->getQueryParams()['action'] ?? $body['action'] ?? '';
        if ($routeName !== 'site_configuration.save' && ($routeName !== 'site_configuration' || $legacyAction !== 'save')) {
            return $handler->handle($request);
        }

        $sites = $body['data']['site'] ?? [];
        $languages = $body['data']['site_language'] ?? [];
        if (!is_array($sites) || $sites === [] || !is_array($languages)) {
            return $handler->handle($request);
        }
        $root = array_key_first($sites);
        $languageRows = $sites[$root]['languages'] ?? '';
        if (!is_string($languageRows) || $languageRows === '') {
            return $handler->handle($request);
        }

        try {
            $site = SiteLanguageGlossaryData::siteByRootPage($root);
        } catch (SiteNotFoundException $error) {
            return $handler->handle($request);
        }
        $raw = GeneralUtility::makeInstance(SiteConfiguration::class)->load($site->getIdentifier());
        $stored = $raw['languages'] ?? [];

        // TYPO3 merges by YAML list position, including language rows that are collapsed in the form.
        $field = DeepLTerminologyStore::SITE_LANGUAGE_FIELD;
        $columns = null;
        foreach (array_values(GeneralUtility::trimExplode(',', $languageRows, true)) as $index => $row) {
            $language = $languages[$row] ?? null;
            $previous = $stored[$index][$field] ?? null;
            if ($language === null) {
                $original = $stored[$row] ?? [];
                $value = $original[$field] ?? null;
                if ($value === null || $previous === null || is_array($previous) === is_array($value)) {
                    continue;
                }
                // Submit the displaced row so the core can merge the glossary field with the destination type.
                $columns ??= GeneralUtility::makeInstance(SiteTcaConfiguration::class)->getTca()['site_language']['columns'];
                $language = array_intersect_key($original, $columns);
            }
            $value = $language[$field] ?? null;
            if ($value !== null) {
                $ids = DeepLTerminologyStore::selectedIds($value);
                $language[$field] = is_array($previous) ? $ids : implode(',', $ids);
                $body['data']['site_language'][$row] = $language;
            }
        }
        return $handler->handle($request->withParsedBody($body));
    }
}
