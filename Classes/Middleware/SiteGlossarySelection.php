<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ThieleUndKlose\Autotranslate\Service\DeepLTerminologyStore;
use ThieleUndKlose\Autotranslate\Service\ManagedGlossaryService;
use ThieleUndKlose\Autotranslate\Translation\GlossaryMode;
use ThieleUndKlose\Autotranslate\UserFunction\FormEngine\SiteLanguageGlossaryData;
use TYPO3\CMS\Backend\Configuration\SiteTcaConfiguration;
use TYPO3\CMS\Backend\Routing\Route;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Configuration\SiteConfiguration;
use TYPO3\CMS\Core\Configuration\Processor\Placeholder\EnvPlaceholderProcessor;
use TYPO3\CMS\Core\Configuration\Processor\Placeholder\EnvVariableProcessor;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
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
        if (!is_array($sites) || $sites === [] || !is_array($languages) || !empty($body['closeDoc'])
            || (empty($body['doSave']) && empty($body['_savedok']) && empty($body['_saveandclosedok']))) {
            return $handler->handle($request);
        }
        $root = array_key_first($sites);
        $siteFields = $sites[$root];
        if (!is_array($siteFields)) {
            return $handler->handle($request);
        }

        try {
            $site = SiteLanguageGlossaryData::siteByRootPage($root);
        } catch (SiteNotFoundException $error) {
            $site = null;
        }
        $rootPageId = $site === null ? (int)($body['rootPageId'] ?? 0) : $site->getRootPageId();
        $persisted = $site === null ? [] : $site->getConfiguration();
        $stored = $site === null ? [] : (GeneralUtility::makeInstance(SiteConfiguration::class)->load($site->getIdentifier())['languages'] ?? []);
        $languageRows = $siteFields['languages'] ?? implode(',', array_keys($stored));
        if ($rootPageId <= 0 || !is_string($languageRows) || $languageRows === '') {
            return $handler->handle($request);
        }

        $field = DeepLTerminologyStore::SITE_LANGUAGE_FIELD;
        // The glossary check uses a Site object. Only overlay fields it needs from the raw form.
        // TYPO3 resolves unrelated inline row IDs, such as base variants, when it saves the form.
        $glossarySiteFields = array_fill_keys([
            'autotranslateGlossaryMode', 'autotranslateUseDeeplGlossary', 'autotranslateGlobalGlossaries', 'deeplAuthKey',
        ], true);
        $glossaryLanguageFields = array_fill_keys(['languageId', 'locale', 'enabled', 'deeplSourceLang', 'deeplTargetLang', $field], true);
        $candidate = array_intersect_key($siteFields, $glossarySiteFields) + $persisted;
        $candidate['languages'] = [];
        $hasFullSelection = false;
        $columns = null;
        foreach (array_values(GeneralUtility::trimExplode(',', $languageRows, true)) as $index => $row) {
            $currentLanguage = $persisted['languages'][$row] ?? [];
            $candidateLanguage = array_intersect_key($languages[$row] ?? [], $glossaryLanguageFields) + $currentLanguage;
            if ($candidateLanguage !== []) {
                if (str_starts_with((string)$row, 'NEW') && (int)($candidateLanguage['languageId'] ?? 0) === PHP_INT_MAX) {
                    $candidateLanguage['languageId'] = PHP_INT_MAX - $index;
                }
                $candidate['languages'][] = $candidateLanguage;
                $hasFullSelection = $hasFullSelection || count(DeepLTerminologyStore::selectedIds($candidateLanguage[$field] ?? null))
                    >= DeepLTerminologyStore::MAX_TRANSLATION_GLOSSARIES;
            }
            // TYPO3 merges by YAML list position, including language rows that are collapsed in the form.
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
        array_walk_recursive($candidate, static function (&$value): void {
            if (!is_string($value) || !str_contains($value, '%env(')) {
                return;
            }
            if (class_exists(EnvPlaceholderProcessor::class)) {
                $value = GeneralUtility::makeInstance(EnvPlaceholderProcessor::class)->process($value);
                return;
            }
            $processor = GeneralUtility::makeInstance(EnvVariableProcessor::class);
            $value = preg_replace_callback('/%env\(([^%()]+)\)%/', static function (array $match) use ($processor): string {
                try {
                    return (string)$processor->process($match[1], []);
                } catch (\UnexpectedValueException $error) {
                    return $match[0];
                }
            }, $value);
        });
        if ($hasFullSelection || ManagedGlossaryService::mode($candidate) === GlossaryMode::NATIVE) {
            $saving = false;
            try {
                $identifier = $site === null ? (string)($siteFields['identifier'] ?? '') : $site->getIdentifier();
                return GeneralUtility::makeInstance(ManagedGlossaryService::class)->saveSiteGlossaryChange(
                    new Site($identifier, $rootPageId, $candidate),
                    static function () use ($handler, $request, $body, &$saving): ResponseInterface {
                        $saving = true;
                        return $handler->handle($request->withParsedBody($body));
                    }
                );
            } catch (\RuntimeException | \JsonException $error) {
                if ($saving) {
                    throw $error;
                }
                $severity = class_exists(ContextualFeedbackSeverity::class) ? ContextualFeedbackSeverity::ERROR : FlashMessage::ERROR;
                $message = new FlashMessage($error->getMessage(), 'AutoTranslate glossaries', $severity, true);
                GeneralUtility::makeInstance(FlashMessageService::class)->getMessageQueueByIdentifier()->enqueue($message);
                $builder = GeneralUtility::makeInstance(UriBuilder::class);
                $route = $site !== null && $routeName !== 'site_configuration' ? 'site_configuration.edit' : 'site_configuration';
                $parameters = $site === null ? [] : ['site' => $site->getIdentifier(), 'action' => 'edit'];
                return new RedirectResponse($builder->buildUriFromRoute($route, $parameters));
            }
        }
        return $handler->handle($request->withParsedBody($body));
    }
}
