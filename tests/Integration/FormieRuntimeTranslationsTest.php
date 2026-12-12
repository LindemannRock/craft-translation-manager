<?php
/**
 * Translation Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\translationmanager\tests\Integration;

use Craft;
use lindemannrock\translationmanager\integrations\FormieRuntimeTranslations;
use lindemannrock\translationmanager\models\Settings;
use lindemannrock\translationmanager\records\TranslationRecord;
use lindemannrock\translationmanager\tests\TestCase;
use verbb\formie\elements\Submission;
use verbb\formie\fields\Recipients;
use verbb\formie\fields\SingleLineText;
use verbb\formie\Formie;
use verbb\formie\models\RichText;

/**
 * @since 5.37.0
 */
final class FormieRuntimeTranslationsTest extends TestCase
{
    public function testSharedRichTextRetainsItsCatalogRowsThroughSaveAndRescan(): void
    {
        $site = Craft::$app->getSites()->getSiteByHandle('translationArabic');
        self::assertNotNull($site);
        $this->settings()->autoGenerate = false;
        $this->settings()->runtimeTranslationSource = Settings::RUNTIME_SOURCE_DATABASE;
        $forms = Formie::$plugin->getForms();
        $provider = new \lindemannrock\translationmanager\integrations\FormieIntegration();
        $transaction = Craft::$app->getDb()->beginTransaction();
        $oldAlias = Craft::getAlias('@translations');
        $path = Craft::$app->getPath()->getTempPath() . '/formie-messages-' . bin2hex(random_bytes(6));
        try {
            Craft::setAlias('@translations', $path);
            $this->settings()->generationPath = '@translations';
            $messages = [];
            $rows = [];
            foreach (['successMessage', 'errorMessage'] as $key) {
                $source = '<p>' . self::MARKER . $key . '.</p><p>Second paragraph.</p>';
                $messages[$key] = RichText::fromHtml(str_replace('<p>', '<p style="text-align: start;">', $source));
                $this->translations->createOrUpdateTranslation($source, 'formie.first.message.' . $key, 'formie');
                $row = TranslationRecord::findOne(['category' => 'formie', 'source' => $source, 'language' => $site->language]);
                self::assertNotNull($row);
                $row->translation = '<p>Premier ' . $key . '</p><p>Deuxième</p>';
                self::assertTrue($this->translations->saveTranslation($row));
                $rows[$key] = $row;
            }

            // A different language may already use Formie 4's current key.
            $english = TranslationRecord::findOne(['category' => 'formie', 'source' => $rows['successMessage']->source, 'language' => 'en']);
            self::assertNotNull($english);
            $currentSource = $messages['successMessage']->toHtml();
            $english->source = $english->translationKey = $english->translation = $currentSource;
            $english->sourceHash = md5($currentSource);
            self::assertTrue($english->save());

            $shared = [];
            foreach (['first', 'second'] as $handle) {
                $shared[] = Formie::$plugin->getFactories()->form([
                    'handle' => $handle,
                    'title' => self::MARKER . $handle,
                ])->singleLineTextField('answer')->settings($messages)->create();
            }

            foreach (['save', 'rescan'] as $operation) {
                $forms->invalidateFormCaches();
                if ($operation === 'save') {
                    self::assertTrue(Craft::$app->getElements()->saveElement($shared[0]));
                } else {
                    foreach ($rows as $row) {
                        TranslationRecord::updateAll(['status' => 'unused'], ['id' => $row->id]);
                    }
                    self::assertGreaterThanOrEqual(2, $provider->captureAll()['processed']);
                }

                $visitor = clone $shared[0];
                (new FormieRuntimeTranslations())->apply($visitor, $site);
                foreach ($rows as $key => $row) {
                    $sameRow = TranslationRecord::findOne($row->id);
                    self::assertNotNull($sameRow);
                    self::assertSame('translated', $sameRow->status);
                    self::assertSame($row->translation, $sameRow->translation);
                    self::assertSame('Premier ' . $key . '<br>Deuxième', $visitor->settings->$key->toHtml());
                    self::assertFalse(TranslationRecord::find()->where(['source' => $messages[$key]->toHtml(), 'category' => 'formie', 'language' => $site->language])->exists());
                }
            }

            self::assertSame('translated', TranslationRecord::findOne($english->id)?->status);
            self::assertFalse(TranslationRecord::find()->where(['source' => $rows['successMessage']->source, 'language' => 'en', 'category' => 'formie'])->exists());

            $result = \lindemannrock\translationmanager\TranslationManager::getInstance()->generate->generateProviderTranslations('formie');
            self::assertTrue($result['success']);
            $this->settings()->runtimeTranslationSource = Settings::RUNTIME_SOURCE_PHP_FILES;
            $visitor = clone $shared[0];
            (new FormieRuntimeTranslations())->apply($visitor, $site);
            foreach ($rows as $key => $row) {
                self::assertSame('Premier ' . $key . '<br>Deuxième', $visitor->settings->$key->toHtml());
            }

            foreach ($shared as $index => $form) {
                foreach (array_keys($rows) as $key) {
                    $form->settings->$key = RichText::from('Replacement ' . $key);
                }
                $forms->invalidateFormCaches();
                self::assertTrue(Craft::$app->getElements()->saveElement($form));
                foreach ($rows as $row) {
                    self::assertSame($index === 0 ? 'translated' : 'unused', TranslationRecord::findOne($row->id)?->status);
                }
            }
        } finally {
            $transaction->rollBack();
            $forms->invalidateFormCaches();
            Craft::setAlias('@translations', $oldAlias);
            \craft\helpers\FileHelper::removeDirectory($path);
        }
    }

    public function testVisitorWordingPreservesNativeOverridesReferencesAndSubmittedValues(): void
    {
        $site = Craft::$app->getSites()->getSiteByHandle('translationArabic');
        self::assertNotNull($site);
        $this->settings()->runtimeTranslationSource = Settings::RUNTIME_SOURCE_DATABASE;
        $this->settings()->autoGenerate = false;
        $originalSite = Craft::$app->getSites()->getCurrentSite();
        $transaction = Craft::$app->getDb()->beginTransaction();
        try {
            $source = self::MARKER . 'shared_answer';
            $hint = self::MARKER . 'hint';
            $required = self::MARKER . 'enter {label}';
            $rich = self::MARKER . 'thank <strong>{field:answer}</strong>';
            $legacy = '<p>' . $source . '</p><p>Thank you.</p>';
            $form = Formie::$plugin->getFactories()->form([
                'handle' => 'catalogPresentationTest',
                'title' => self::MARKER . 'form',
            ])->singleLineTextField('answer', [
                'label' => $source,
                'required' => true,
                'placeholder' => $hint,
                'validationMessages' => ['required' => $required, 'unique' => 'Untranslated custom message'],
            ])->dropdownField('degree', [
                'options' => [
                    ['label' => $hint, 'value' => ''],
                    ['label' => $source, 'value' => 'Master'],
                ],
            ])->recipientsField('team', [
                'displayType' => 'radio',
                'label' => $source,
                'options' => [['label' => $hint, 'value' => 'support@example.test']],
            ])->settings([
                'successMessage' => RichText::fromHtml($rich),
                'errorMessage' => RichText::fromHtml(str_replace('<p>', '<p style="text-align: start;">', $legacy)),
            ])->create();

            foreach ([$legacy => '<p>Premier</p><p>Deuxième</p>', $source => 'Réponse', $hint => 'Votre texte', $required => 'Saisissez {label}', $rich => 'Merci <em>{field:answer}</em>'] as $key => $value) {
                $this->translations->createOrUpdateTranslation($key, 'formie.catalogPresentationTest', 'formie');
                $row = TranslationRecord::findOne(['source' => $key, 'category' => 'formie', 'language' => $site->language]);
                self::assertNotNull($row);
                $row->translation = $value;
                self::assertTrue($this->translations->saveTranslation($row));
            }

            $sourceTeam = $form->getFieldByHandle('team');
            self::assertInstanceOf(Recipients::class, $sourceTeam);
            $routes = $sourceTeam->options;
            self::assertSame('support@example.test', $routes[0]['value']);

            $runtime = new FormieRuntimeTranslations();
            $english = clone $form;
            $runtime->apply($english, Craft::$app->getSites()->getPrimarySite());
            $englishField = $english->getFieldByHandle('answer');
            self::assertInstanceOf(SingleLineText::class, $englishField);
            self::assertSame($source, $englishField->label);

            $visitor = clone $form;
            $submission = new Submission();
            $submission->setForm($visitor);
            $submission->setFieldValue('answer', 'Original visitor value');
            $runtime->apply($visitor, $site, true);
            $field = $visitor->getFieldByHandle('answer');
            self::assertInstanceOf(SingleLineText::class, $field);
            self::assertSame('Réponse', $field->label);
            $degree = $visitor->getFieldByHandle('degree');
            self::assertInstanceOf(\verbb\formie\fields\Dropdown::class, $degree);
            self::assertSame(['' => 'Votre texte', 'Master' => 'Réponse'], array_column($degree->getFieldOptions(), 'label', 'value'));
            $visitorTeam = $visitor->getFieldByHandle('team');
            self::assertInstanceOf(Recipients::class, $visitorTeam);
            self::assertSame('Réponse', $visitorTeam->label);
            self::assertSame($routes, $visitorTeam->options);
            $display = $visitorTeam->getDisplayTypeField();
            self::assertInstanceOf(\verbb\formie\base\OptionsField::class, $display);
            $event = new \craft\events\TemplateEvent(['variables' => ['form' => $visitor, 'originalField' => $visitorTeam, 'field' => $display]]);
            $runtime->applyRecipientLabels($event);
            $displayRows = $display->getFieldOptions();
            $displayRows[0]['label'] = 'Votre texte';
            self::assertSame($displayRows, $event->variables['fieldOptions']);
            self::assertSame('Votre texte', $field->placeholder);
            self::assertSame('Saisissez Réponse', $field->getValidationMessage('required'));
            self::assertSame('Untranslated custom message', $field->getValidationMessage('unique'));
            self::assertSame('Premier<br>Deuxième', $visitor->settings->errorMessage->toHtml());
            self::assertSame('Merci <em>Original visitor value</em>', $visitor->settings->successMessage->toHtml($submission));
            self::assertSame('Original visitor value', $submission->getFieldValue('answer'));

            // Even explicit site wording that is itself an English catalog key has priority.
            $native = Formie::$plugin->getFormSiteOverrides();
            $native->saveTranslationBundle((int)$form->id, (int)$site->id, [
                'settings' => [
                    'errorMessage' => RichText::from($source)->getValue(),
                    'successMessage' => RichText::fromHtml('<strong>Native</strong>')->getValue(),
                ],
                'fieldOverrides' => [
                    $degree->definitionId => ['options' => [['value' => 'Master', 'label' => $hint]]],
                    $field->definitionId => ['label' => $hint, 'validationMessages' => ['required' => $hint]],
                ],
            ]);
            $localized = $native->applyToForm($form, (int)$site->id, true);
            $runtime->apply($localized, $site);
            $nativeDegree = $localized->getFieldByHandle('degree');
            self::assertInstanceOf(\verbb\formie\fields\Dropdown::class, $nativeDegree);
            self::assertSame(['' => 'Votre texte', 'Master' => $hint], array_column($nativeDegree->getFieldOptions(), 'label', 'value'));
            $nativeField = $localized->getFieldByHandle('answer');
            self::assertInstanceOf(SingleLineText::class, $nativeField);
            self::assertSame($hint, $nativeField->label);
            self::assertSame($hint, $nativeField->validationMessages['required']);
            self::assertSame('Votre texte', $nativeField->placeholder);
            self::assertSame($source, $localized->settings->errorMessage->toHtml());

            // Full-page validation resolves the site explicitly for submission, then renders by handle.
            Craft::$app->getSites()->setCurrentSite($site);
            $forms = Formie::$plugin->getForms();
            $postedForm = $forms->getFormByHandle($form->handle, (int)$site->id);
            self::assertNotNull($postedForm);
            $rejected = new Submission(['scenario' => Submission::SCENARIO_LIVE]);
            $rejected->setForm($postedForm);
            $rejected->setFieldValue('answer', '');
            $runtime->apply($postedForm, $site, true);
            self::assertFalse($rejected->validate(['field:answer']));
            $cached = $forms->getFormByHandle($form->handle);
            self::assertNotNull($cached);
            $cachedField = $cached->getFieldByHandle('answer');
            self::assertInstanceOf(SingleLineText::class, $cachedField);
            self::assertSame($source, $cachedField->label);
            $runtime->apply($cached, $site);
            $redisplayed = $cached->getFieldByHandle('answer');
            self::assertInstanceOf(SingleLineText::class, $redisplayed);
            $cached->setCurrentSubmission($rejected);
            $html = Formie::$plugin->getRendering()->renderField($cached, $redisplayed);
            $document = new \DOMDocument();
            self::assertTrue($document->loadHTML((string)$html, LIBXML_NOERROR | LIBXML_NOWARNING));
            $visibleLabel = (new \DOMXPath($document))->evaluate('string(//label[@data-formie-field-label]/text()[1])');
            self::assertSame($hint, trim((string)$visibleLabel, " \t\r\n\xc2\xa0"));
            self::assertSame($hint, $redisplayed->validationMessages['required']);
            self::assertSame('Votre texte', $redisplayed->placeholder);
            self::assertSame($source, $cached->settings->errorMessage->toHtml());
            self::assertSame('<strong>Native</strong>', $cached->settings->successMessage->toHtml());
            $formField = $form->getFieldByHandle('answer');
            self::assertInstanceOf(SingleLineText::class, $formField);
            self::assertSame($source, $formField->label);
            self::assertSame($rich, $form->settings->successMessage->toHtml());
        } finally {
            Craft::$app->getSites()->setCurrentSite($originalSite);
            $transaction->rollBack();
        }
    }
}
