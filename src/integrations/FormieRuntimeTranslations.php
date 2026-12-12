<?php
/**
 * Translation Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

namespace lindemannrock\translationmanager\integrations;

use craft\events\TemplateEvent;
use craft\models\Site;
use lindemannrock\translationmanager\i18n\LocaleMappingDbMessageSource;
use lindemannrock\translationmanager\i18n\LocaleMappingPhpMessageSource;
use lindemannrock\translationmanager\models\Settings;
use lindemannrock\translationmanager\TranslationManager;
use verbb\formie\elements\Form;
use verbb\formie\fields\Recipients;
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
    /** @var WeakMap<Form,string> */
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

        $this->applied[$form] = $language;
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
            $properties = array_unique(array_merge(
                $field::translatableProperties(),
                [
                    'label', 'placeholder', 'instructions', 'otherOptionLabel', 'toggleCheckboxLabel',
                    'startLabel', 'endLabel', 'addRowLabel', 'uploadLocationText', 'confirmationLabel',
                    'dateSelectionLabel', 'slotSelectionLabel', 'serviceSelectionLabel', 'datePlaceholder',
                    'slotPlaceholder', 'servicePlaceholder', 'fullSlotErrorMessage', 'capacityTemplate', 'fullyBookedText',
                    'googleReviewButtonLabel', 'googleReviewMessageHigh', 'googleReviewMessageMedium', 'googleReviewMessageLow',
                ],
            ));
            foreach ($properties as $key) {
                // Defaults are answers. Only authored presentation text belongs in the catalog.
                if ($key === 'defaultValue' || !property_exists($field, $key) || !isset($field->$key)) {
                    continue;
                }
                $value = $field->$key;
                if ($value instanceof RichText) {
                    $field->$key = array_key_exists($key, $native)
                        ? RichText::from($native[$key])
                        : $this->translateRichText($catalog, $value);
                } elseif (is_string($value)) {
                    $field->$key = $native[$key] ?? $this->lookup($catalog, $value) ?? $value;
                }
            }

            foreach (['options', 'likertRows', 'customLabels'] as $key) {
                if (!($field instanceof Recipients) && property_exists($field, $key) && is_array($field->$key)) {
                    $field->$key = $this->translateOptions($catalog, $field->$key, $native[$key] ?? []);
                }
            }
            if ($field::class === 'lindemannrock\formiebookingslotfield\fields\BookingSlot') {
                $field->services = $this->translateOptions($catalog, $field->services, []);
            }
            if (property_exists($field, 'columns') && is_array($field->columns)) {
                $headings = array_column($native['columns'] ?? [], 'heading', 'handle');
                foreach ($field->columns as &$column) {
                    if (isset($column['heading'])) {
                        $column['heading'] = $headings[$column['handle'] ?? '']
                            ?? $this->lookup($catalog, $column['heading']) ?? $column['heading'];
                    }
                    if (isset($column['options']) && is_array($column['options'])) {
                        $column['options'] = $this->translateOptions($catalog, $column['options'], []);
                    }
                }
                unset($column);
            }
            $nativeMessages = $native['validationMessages'] ?? [];
            foreach (array_diff_key($field->validationMessages, $nativeMessages) as $key => $message) {
                if (is_string($message)) {
                    $field->validationMessages[$key] = $this->lookup($catalog, $message) ?? $message;
                }
            }
            $field->validationMessages = array_replace($field->validationMessages, $nativeMessages);
        }

        if (is_string($form->title)) {
            $form->title = $formOverrides['title'] ?? $this->lookup($catalog, $form->title) ?? $form->title;
        }
        foreach ($form->getPages() as $page) {
            $overrides = $formOverrides['pages'] ?? [];
            $native = $overrides[$page->uid] ?? $overrides[$page->id] ?? $overrides[$page->getHandle()] ?? [];
            $page->label = $native['label'] ?? $this->lookup($catalog, $page->label) ?? $page->label;
            $buttons = $page->getPageSettings();
            foreach (['submitButtonLabel', 'backButtonLabel', 'saveButtonLabel'] as $key) {
                if (is_string($buttons->$key)) {
                    $buttons->$key = $native['settings'][$key] ?? $this->lookup($catalog, $buttons->$key) ?? $buttons->$key;
                }
            }
        }

        foreach ($form->settings::translatableRichTextProperties() as $key) {
            if (array_key_exists($key, $formOverrides['settings'] ?? [])) {
                $form->settings->$key = RichText::from($formOverrides['settings'][$key]);
                continue;
            }
            if ($form->settings->$key instanceof RichText) {
                $form->settings->$key = $this->translateRichText($catalog, $form->settings->$key);
            }
        }
    }

    /**
     * Formie signs recipient choices with their original label and routing address.
     * Translate the display rows after Formie has generated their signed values.
     *
     * @internal
     * @since 5.37.2
     */
    public function applyRecipientLabels(TemplateEvent $event): void
    {
        $form = $event->variables['form'] ?? null;
        $recipient = $event->variables['originalField'] ?? null;
        $display = $event->variables['field'] ?? null;
        if (!$form instanceof Form || !isset($this->applied[$form]) || !$recipient instanceof Recipients
            || !$display instanceof \verbb\formie\base\OptionsField) {
            return;
        }
        $rows = $event->variables['fieldOptions'] ?? $display->getFieldOptions();
        $event->variables['fieldOptions'] = $this->translateOptions($this->catalogs[$this->applied[$form]], $rows, []);
    }

    /** @param array<string,string> $catalog */
    private function translateRichText(array $catalog, RichText $value): RichText
    {
        if ($value->isEmpty()) {
            return $value;
        }
        $sources = self::richTextSources($value);
        $source = $sources->current();
        foreach ($sources as $key) {
            $translation = $this->lookup($catalog, $key);
            if ($translation !== null) {
                return $translation === $source ? $value : RichText::fromHtml($translation);
            }
        }
        return $value;
    }

    /**
     * Exact catalog keys, in visitor lookup order.
     *
     * @internal
     * @return \Generator<int,string>
     */
    public static function richTextSources(RichText $value): \Generator
    {
        yield $value->toHtml();
        $paragraphs = $value->toHtml(null, false);
        yield $paragraphs;
        yield str_replace('<p style="text-align: start;">', '<p>', $paragraphs);
    }

    /**
     * @param array<string,string> $catalog
     */
    private function translateOptions(array $catalog, array $rows, array $overrides): array
    {
        $native = [];
        foreach ($overrides as $override) {
            if (isset($override['value'], $override['label'])) {
                $native[$override['optionValue'] ?? $override['value']] = $override['label'];
            }
        }
        foreach ($rows as &$row) {
            if (!is_array($row)) {
                continue;
            }
            foreach (['label', 'optgroup'] as $key) {
                if (isset($row[$key]) && is_string($row[$key])) {
                    $override = $key === 'label' && isset($row['value']) ? ($native[$row['value']] ?? null) : null;
                    $row[$key] = $override ?? $this->lookup($catalog, $row[$key]) ?? $row[$key];
                }
            }
        }
        return $rows;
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
        return is_string($text) && trim($text) !== '' ? $text : null;
    }
}
