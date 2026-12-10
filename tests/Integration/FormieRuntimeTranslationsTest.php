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
            $form = Formie::$plugin->getFactories()->form([
                'handle' => 'catalogPresentationTest',
                'title' => self::MARKER . 'form',
            ])->singleLineTextField('answer', [
                'label' => $source,
                'required' => true,
                'placeholder' => $hint,
                'validationMessages' => ['required' => $required, 'unique' => 'Untranslated custom message'],
            ])->recipientsField('team', [
                'label' => $source,
                'options' => [['label' => $hint, 'value' => 'support@example.test']],
            ])->settings([
                'successMessage' => RichText::fromHtml($rich),
                'errorMessage' => RichText::from($source),
            ])->create();

            foreach ([$source => 'Réponse', $hint => 'Votre texte', $required => 'Saisissez {label}', $rich => 'Merci <em>{field:answer}</em>'] as $key => $value) {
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
            $visitorTeam = $visitor->getFieldByHandle('team');
            self::assertInstanceOf(Recipients::class, $visitorTeam);
            self::assertSame('Réponse', $visitorTeam->label);
            self::assertSame($routes, $visitorTeam->options);
            self::assertSame('Votre texte', $field->placeholder);
            self::assertSame('Saisissez Réponse', $field->getValidationMessage('required'));
            self::assertSame('Untranslated custom message', $field->getValidationMessage('unique'));
            self::assertSame('Réponse', $visitor->settings->errorMessage->toHtml());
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
                    $field->definitionId => ['label' => $hint, 'validationMessages' => ['required' => $hint]],
                ],
            ]);
            $localized = $native->applyToForm($form, (int)$site->id, true);
            $runtime->apply($localized, $site);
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
