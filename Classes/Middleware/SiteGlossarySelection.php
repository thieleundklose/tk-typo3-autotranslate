<?php

declare(strict_types=1);

namespace ThieleUndKlose\Autotranslate\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ThieleUndKlose\Autotranslate\Service\DeepLTerminologyStore;
use ThieleUndKlose\Autotranslate\Service\ManagedGlossaryService;
use ThieleUndKlose\Autotranslate\UserFunction\FormEngine\OriginalSiteIdentifier;
use ThieleUndKlose\Autotranslate\UserFunction\FormEngine\SiteConfigurationRevisionData;
use ThieleUndKlose\Autotranslate\UserFunction\FormEngine\SiteLanguageGlossaryData;
use TYPO3\CMS\Backend\Configuration\SiteTcaConfiguration;
use TYPO3\CMS\Backend\Routing\Route;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Core\Configuration\SiteConfiguration;
use TYPO3\CMS\Core\Configuration\SiteWriter;
use TYPO3\CMS\Core\Configuration\Processor\Placeholder\EnvPlaceholderProcessor;
use TYPO3\CMS\Core\Configuration\Processor\Placeholder\EnvVariableProcessor;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Http\Stream;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\StringUtility;

final class SiteGlossarySelection implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $route = $request->getAttribute('route');
        $body = $request->getParsedBody();
        if (!$route instanceof Route) {
            return $handler->handle($request);
        }
        $body = is_array($body) ? $body : [];
        $routeName = $route->getOption('_identifier');
        $legacy = (new Typo3Version())->getMajorVersion() < 12;
        $legacyAction = $request->getQueryParams()['action'] ?? $body['action'] ?? '';
        $delete = $routeName === 'site_configuration.delete' || ($routeName === 'site_configuration' && $legacy && $legacyAction === 'delete');
        $save = $request->getMethod() === 'POST'
            && ($routeName === 'site_configuration.save' || ($routeName === 'site_configuration' && $legacy && $legacyAction === 'save'))
            && empty($body['closeDoc'])
            && (!empty($body['doSave']) || !empty($body['_savedok']) || !empty($body['_saveandclosedok']));
        $overview = $routeName === 'site_configuration' && (!$legacy || $legacyAction === '' || $legacyAction === 'overview');
        if (!$save && !$delete && !$overview) {
            return $handler->handle($request);
        }
        $deleteIdentifier = $delete ? ($legacy ? ($request->getQueryParams()['site'] ?? '') : ($body['site'] ?? '')) : null;
        if ($delete && (!is_string($deleteIdentifier) || $deleteIdentifier === '')) {
            return $handler->handle($request);
        }

        $revision = null;
        if ($delete) {
            if ($legacy) {
                $submittedRevision = $request->getQueryParams()[OriginalSiteIdentifier::REVISION_FIELD] ?? null;
                $revision = is_string($submittedRevision) ? $submittedRevision : null;
            } else {
                [$deleteIdentifier, $revision] = array_pad(explode(':', $deleteIdentifier, 2), 2, null);
                $body['site'] = $deleteIdentifier;
            }
        }

        $target = $route->getOption('target');
        if (!is_callable($target) && (!is_string($target) || !str_contains($target, '::'))) {
            return $handler->handle($request);
        }
        // The core dispatcher validates the original route before invoking its target.
        $route = clone $route;
        $route->setOption('target', function (ServerRequestInterface $request) use ($target, $body, $delete, $deleteIdentifier, $legacy, $overview, $revision): ResponseInterface {
            $controller = $target;
            if (is_string($target) && str_contains($target, '::')) {
                [$class, $method] = explode('::', $target, 2);
                $controller = [GeneralUtility::makeInstance($class), $method];
            }
            if ($overview) {
                return GeneralUtility::makeInstance(ManagedGlossaryService::class)->withSiteGlossaryLock(
                    fn (): ResponseInterface => $this->addDeleteRevisions($controller($request), $legacy)
                );
            }
            return $this->handleSiteChange($request, $controller, $body, $delete, $deleteIdentifier, $legacy, $revision);
        });
        return $handler->handle($request->withAttribute('route', $route));
    }

    private function handleSiteChange(
        ServerRequestInterface $request, callable $controller, array $body, bool $delete, ?string $deleteIdentifier, bool $legacy, ?string $revision
    ): ResponseInterface {
        $glossaries = GeneralUtility::makeInstance(ManagedGlossaryService::class);
        $writing = false;
        $editIdentifier = null;
        $persisted = null;
        try {
            return $glossaries->withSiteGlossaryLock(function (SiteFinder $sites) use (
                $request, $controller, $body, $delete, $deleteIdentifier, $legacy, $revision, $glossaries, &$writing, &$editIdentifier, &$persisted
            ): ResponseInterface {
                if ($delete) {
                    try {
                        $site = $sites->getSiteByIdentifier($deleteIdentifier);
                    } catch (SiteNotFoundException $error) {
                        $site = null;
                    }
                    if ($site === null || $revision !== $this->deleteRevision($deleteIdentifier)) {
                        throw new \RuntimeException('The site configuration changed while the overview was open. Reload the Sites module before deleting.');
                    }
                    $persisted = static fn (): bool => !isset($sites->getAllSites(false)[$deleteIdentifier]);
                    $glossaries->prepareSiteGlossaryRemoval($site);
                    SiteConfigurationRevisionData::invalidate($deleteIdentifier);
                    if (!$legacy) {
                        $request = $request->withParsedBody($body);
                    }
                } else {
                    $request = $this->prepareSave($request, $body, $glossaries, $sites, $editIdentifier, $persisted, $writing);
                }
                $writing = true;
                return $controller($request);
            }, static function () use (&$writing, &$persisted) {
                return $writing && $persisted !== null ? $persisted() : false;
            });
        } catch (\RuntimeException | \JsonException $error) {
            if ($writing) {
                throw $error;
            }
            $severity = class_exists(ContextualFeedbackSeverity::class) ? ContextualFeedbackSeverity::ERROR : FlashMessage::ERROR;
            $message = new FlashMessage($error->getMessage(), 'AutoTranslate glossaries', $severity, true);
            GeneralUtility::makeInstance(FlashMessageService::class)->getMessageQueueByIdentifier()->enqueue($message);
            $builder = GeneralUtility::makeInstance(UriBuilder::class);
            $route = $editIdentifier !== null && !$legacy ? 'site_configuration.edit' : 'site_configuration';
            $parameters = $editIdentifier === null ? [] : ['site' => $editIdentifier, 'action' => 'edit'];
            return new RedirectResponse($builder->buildUriFromRoute($route, $parameters));
        }
    }

    private function addDeleteRevisions(ResponseInterface $response, bool $legacy): ResponseInterface
    {
        if ($response->getStatusCode() !== 200 || !str_contains($response->getHeaderLine('Content-Type'), 'text/html')) {
            return $response;
        }

        $document = new \DOMDocument();
        if (!$document->loadHTML((string)$response->getBody(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return $response;
        }
        $xpath = new \DOMXPath($document);
        $controls = $xpath->query($legacy
            ? '//a[contains(concat(" ", normalize-space(@class), " "), " t3js-modal-trigger ") and @href]'
            : '//button[@form="form-site-configuration-delete" and @name="site" and @value]');
        $revisions = [];
        foreach ($controls as $control) {
            if ($legacy) {
                $href = $control->getAttribute('href');
                parse_str(parse_url($href, PHP_URL_QUERY) ?? '', $parameters);
                if (($parameters['action'] ?? '') !== 'delete' || !is_string($parameters['site'] ?? null)) {
                    continue;
                }
                $identifier = $parameters['site'];
            } else {
                $identifier = $control->getAttribute('value');
            }

            $revision = $revisions[$identifier] ??= $this->deleteRevision($identifier);
            if ($legacy) {
                $control->setAttribute('href', $href . '&' . OriginalSiteIdentifier::REVISION_FIELD . '=' . $revision);
            } else {
                // Core submits the clicked button's value with the delete form.
                $control->setAttribute('value', $identifier . ':' . $revision);
            }
        }
        if ($revisions === []) {
            return $response;
        }
        $body = new Stream('php://temp', 'rw');
        $body->write($document->saveHTML());
        $body->rewind();
        return $response->withoutHeader('Content-Length')->withBody($body);
    }

    private function deleteRevision(string $identifier): string
    {
        return SiteConfigurationRevisionData::revision(
            $identifier,
            GeneralUtility::makeInstance(SiteConfiguration::class)->load($identifier)
        );
    }

    private function prepareSave(
        ServerRequestInterface $request, array $body, ManagedGlossaryService $glossaries, SiteFinder $siteFinder, ?string &$editIdentifier, ?callable &$persisted, bool &$writing
    ): ServerRequestInterface {
        $sites = $body['data']['site'] ?? [];
        $languages = $body['data']['site_language'] ?? [];
        if (!is_array($sites) || $sites === []) {
            return $request;
        }
        $root = array_key_first($sites);
        $siteFields = $sites[$root];
        if (!is_array($siteFields)) {
            return $request;
        }

        $site = null;
        $storedConfiguration = [];
        // TYPO3 keys a new site form by a temporary NEW ID and an edit by the root page ID.
        if (!str_starts_with((string)$root, 'NEW')) {
            try {
                $site = SiteLanguageGlossaryData::siteByRootPage($root, $siteFinder);
            } catch (SiteNotFoundException $error) {
                throw new \RuntimeException('This site configuration no longer exists. Reload the Sites module before saving.', 0, $error);
            }
            if (($body[OriginalSiteIdentifier::FIELD] ?? null) !== $site->getIdentifier()) {
                throw new \RuntimeException('This form no longer matches the current site configuration. Reopen the site in the Sites module before saving.');
            }
            $storedConfiguration = GeneralUtility::makeInstance(SiteConfiguration::class)->load($site->getIdentifier());
            if (($body[OriginalSiteIdentifier::REVISION_FIELD] ?? null)
                !== SiteConfigurationRevisionData::revision($site->getIdentifier(), $storedConfiguration)) {
                throw new \RuntimeException('The site configuration changed while this form was open. Reopen the site in the Sites module before saving.');
            }
        }
        $editIdentifier = $site === null ? null : $site->getIdentifier();
        $rootPageId = $site === null ? (int)($body['rootPageId'] ?? 0) : $site->getRootPageId();
        if ($rootPageId <= 0) {
            return $request;
        }
        if ($site === null) {
            try {
                $siteFinder->getSiteByRootPageId($rootPageId);
                throw new \RuntimeException('A site configuration already exists for this root page. Reload the Sites module before saving.');
            } catch (SiteNotFoundException $error) {
                // The root page is still available for the new site.
            }
        }
        if (!is_array($languages)) {
            return $request;
        }
        $persisted = $site === null ? [] : $site->getConfiguration();
        $stored = $storedConfiguration['languages'] ?? [];
        $languageRows = $siteFields['languages'] ?? implode(',', array_keys($stored));
        if (!is_string($languageRows)) {
            return $request;
        }

        $field = DeepLTerminologyStore::SITE_LANGUAGE_FIELD;
        // The glossary check uses a Site object. Only overlay fields it needs from the raw form.
        // TYPO3 resolves unrelated inline row IDs, such as base variants, when it saves the form.
        $glossarySiteFields = array_fill_keys([
            'autotranslateGlossaryMode', 'autotranslateUseDeeplGlossary', 'autotranslateGlobalGlossaries', 'deeplAuthKey',
        ], true);
        $glossaryLanguageFields = array_fill_keys(['languageId', 'locale', 'enabled', 'deeplSourceLang', 'deeplTargetLang', $field], true);
        $candidate = array_intersect_key($siteFields, $glossarySiteFields) + $persisted;
        if (isset($siteFields['deeplAuthKey']) && is_string($siteFields['deeplAuthKey'])) {
            $candidate['deeplAuthKey'] = trim($siteFields['deeplAuthKey']);
        }
        $candidate['languages'] = [];
        $columns = null;
        foreach (array_values(GeneralUtility::trimExplode(',', $languageRows, true)) as $index => $row) {
            $currentLanguage = $persisted['languages'][$row] ?? [];
            $candidateLanguage = array_intersect_key($languages[$row] ?? [], $glossaryLanguageFields) + $currentLanguage;
            if ($candidateLanguage !== []) {
                if (str_starts_with((string)$row, 'NEW') && (int)($candidateLanguage['languageId'] ?? 0) === PHP_INT_MAX) {
                    $candidateLanguage['languageId'] = PHP_INT_MAX - $index;
                }
                $candidate['languages'][] = $candidateLanguage;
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
        // Use the same identifier normalization as the Sites module when projecting the fallback key order.
        $requestedIdentifier = strtolower(preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($siteFields['identifier'] ?? '')));
        if ($requestedIdentifier === '') {
            return $request;
        }
        $identifier = $requestedIdentifier;
        $existing = $siteFinder->getAllSites();
        $renamed = false;
        if (isset($existing[$identifier]) && ($site === null || $existing[$identifier]->getRootPageId() !== $rootPageId)) {
            if ($site !== null) {
                // Core keeps the previous identifier and reports the conflicting rename.
                $identifier = $site->getIdentifier();
            } else {
                do {
                    $identifier = StringUtility::getUniqueId($requestedIdentifier . '-');
                } while (isset($existing[$identifier]));
                $body['data']['site'][$root]['identifier'] = $identifier;
                $renamed = true;
            }
        }
        $persisted = static function () use ($identifier, $site, $siteFinder, $storedConfiguration, $glossaries, $existing, &$writing) {
            $actual = $siteFinder->getAllSites(false);
            if (!isset($actual[$identifier])) {
                return false;
            }
            if ($site === null || GeneralUtility::makeInstance(SiteConfiguration::class)->load($identifier) !== $storedConfiguration) {
                return true;
            }
            if ($site->getIdentifier() !== $identifier) {
                // Core renames the folder before writing the form fields. Only the rename may have persisted.
                return [
                    'plan' => static fn (): array => $glossaries->preparationForRenamedSite($existing, $actual),
                    'revert' => static function () use ($identifier, $site, &$writing): void {
                        $writer = class_exists(SiteWriter::class) ? SiteWriter::class : SiteConfiguration::class;
                        GeneralUtility::makeInstance($writer)->rename($identifier, $site->getIdentifier());
                        SiteConfigurationRevisionData::invalidate($identifier);
                        $writing = false;
                    },
                ];
            }
            return false;
        };
        $glossaries->prepareSiteGlossarySave(new Site($identifier, $rootPageId, $candidate), $site);
        if ($site !== null && $site->getIdentifier() !== $identifier) {
            SiteConfigurationRevisionData::invalidate($site->getIdentifier());
        }
        if ($renamed) {
            // The core receives an already unique identifier, so show its usual notice here.
            $label = 'LLL:EXT:backend/Resources/Private/Language/locallang_siteconfiguration.xlf:validation.identifierRenamed.';
            $language = $GLOBALS['LANG'];
            $severity = class_exists(ContextualFeedbackSeverity::class) ? ContextualFeedbackSeverity::WARNING : FlashMessage::WARNING;
            $message = new FlashMessage(
                sprintf($language->sL($label . 'message'), $requestedIdentifier, $identifier),
                $language->sL($label . 'title'),
                $severity,
                true
            );
            GeneralUtility::makeInstance(FlashMessageService::class)->getMessageQueueByIdentifier()->enqueue($message);
        }
        return $request->withParsedBody($body);
    }
}
