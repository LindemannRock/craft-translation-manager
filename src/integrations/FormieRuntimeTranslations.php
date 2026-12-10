<?php
/**
 * Translation Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

namespace lindemannrock\translationmanager\integrations;

use craft\models\Site;
use lindemannrock\translationmanager\i18n\LocaleMappingDbMessageSource;
use lindemannrock\translationmanager\i18n\LocaleMappingPhpMessageSource;
use lindemannrock\translationmanager\models\Settings;
use lindemannrock\translationmanager\TranslationManager;
use verbb\formie\elements\Form;
use verbb\formie\Formie;
use verbb\formie\models\RichText;
use verbb\formie\services\RuntimeConfiguration;
use WeakMap;

/**
 * Applies managed wording to a visitor's Formie 4 presentation.
 *
 * @internal
 * @since 5.37.0
 */
final class FormieRuntimeTranslations
{
    /** @var WeakMap<Form,bool> */
    private WeakMap $applied;
    /** @var array<string,array<string,string>> */
    private array $catalogs = [];

    public function __construct()
    {
        $this->applied = new WeakMap();
    }

    public function apply(Form $form, Site $site, bool $forSubmission = false): void
    {
        if (!$form->id || isset($this->applied[$form])) {
            return;
        }

        $settings = TranslationManager::getInstance()->getSettings();
        $language = $settings->mapLanguage($site->language);
        if ($language === $settings->mapLanguage($settings->sourceLanguage)) {
            return;
        }

        $this->applied[$form] = true;
        $catalog = $this->catalogs[$language] ??= $this->loadCatalog($settings, $language);

        $siteId = (int)$site->id;
        $formOverrides = Formie::$plugin->getFormSiteOverrides()->getOverrides($form->id, $siteId);
        // Rendering may receive a shared layout. Visitor submissions already own a clone
        // and their validator holds references to the fields that received the posted values.
        if (!$forSubmission) {
            (new RuntimeConfiguration())->isolate($form);
        }
        $fields = $form->getFieldsRecursively();
        $fieldOverrides = Formie::$plugin->getFieldSiteOverrides()->getOverridesForFieldIds(
            array_column($fields, 'definitionId'),
            $siteId,
        );

        foreach ($fields as $field) {
            $native = $fieldOverrides[$field->definitionId] ?? [];
            foreach (['label', 'placeholder'] as $key) {
                if (array_key_exists($key, $native)) {
                    $field->$key = $native[$key];
                } elseif (is_string($field->$key)) {
                    $field->$key = $this->lookup($catalog, $field->$key) ?? $field->$key;
                }
            }
            $nativeMessages = $native['validationMessages'] ?? [];
            foreach (array_diff_key($field->validationMessages, $nativeMessages) as $key => $message) {
                if (is_string($message)) {
                    $field->validationMessages[$key] = $this->lookup($catalog, $message) ?? $message;
                }
            }
            $field->validationMessages = array_replace($field->validationMessages, $nativeMessages);
        }

        foreach (['errorMessage', 'successMessage'] as $key) {
            if (array_key_exists($key, $formOverrides['settings'] ?? [])) {
                $form->settings->$key = RichText::from($formOverrides['settings'][$key]);
                continue;
            }
            $translation = $this->lookup($catalog, $form->settings->$key->toHtml());
            if ($translation !== null) {
                $form->settings->$key = RichText::fromHtml($translation);
            }
        }
    }

    /** @return array<string,string> */
    private function loadCatalog(Settings $settings, string $language): array
    {
        $messages = [];
        if ($settings->runtimeTranslationSource !== Settings::RUNTIME_SOURCE_DATABASE) {
            $files = new LocaleMappingPhpMessageSource([
                'basePath' => $settings->getGenerationPath(),
                'sourceLanguage' => $settings->sourceLanguage,
            ]);
            $messages = $files->getCatalogMessages('formie', $language);
        }
        if ($settings->runtimeTranslationSource !== Settings::RUNTIME_SOURCE_PHP_FILES) {
            $database = new LocaleMappingDbMessageSource();
            $messages = array_replace($messages, $database->getCatalogMessages('formie', $language));
        }
        return $messages;
    }

    /** @param array<string,string> $catalog */
    private function lookup(array $catalog, string $source): ?string
    {
        $text = $catalog[trim($source)] ?? null;
        return is_string($text) && trim($text) !== '' && $text !== $source ? $text : null;
    }
}
