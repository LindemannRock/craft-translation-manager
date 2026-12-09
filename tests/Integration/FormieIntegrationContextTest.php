<?php
/**
 * LindemannRock Translation Manager
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\translationmanager\tests\Integration;

use lindemannrock\translationmanager\integrations\FormieIntegration;
use lindemannrock\translationmanager\tests\TestCase;
use verbb\formie\fields\Date;
use verbb\formie\fields\Recipients;
use verbb\formie\fields\Repeater;

/**
 * @since 5.33.0
 */
final class FormieIntegrationContextTest extends TestCase
{
    public function testFormieFieldInstructionsAndValidationOverridesKeepTheirSourceContexts(): void
    {
        $field = new \verbb\formie\fields\SingleLineText([
            'handle' => 'name',
            'instructions' => [['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'Full name', 'marks' => [['type' => 'bold']]],
            ]]],
            'validationMessages' => ['required' => 'Enter a name', 'match' => 'Check the format'],
        ]);
        $integration = new FormieIntegration();
        $method = new \ReflectionMethod($integration, 'collectFieldEntries');
        $entries = array_column($method->invoke($integration, 'contact', $field), 'text', 'context');

        self::assertSame('<strong>Full name</strong>', $entries['formie.contact.name.instructions']);
        self::assertSame('Enter a name', $entries['formie.contact.name.error']);
        self::assertSame('Check the format', $entries['formie.contact.name.validation.match']);
    }

    public function testDateCapturesOnlyEnabledLabelsFromTheActiveLayoutWithFixedLimits(): void
    {
        $date = new Date(['handle' => 'when', 'displayType' => 'dropdowns']);
        $date->minDateOption = 'date';
        $date->minDate = '2026-01-01';
        $date->maxDateOption = 'date';
        $date->maxDate = '2026-12-31';
        $date->layouts = [
            'dropdowns' => [
                ['fields' => [
                    ['handle' => 'day', 'enabled' => true, 'label' => 'Pick a day'],
                    ['handle' => 'hour', 'enabled' => false, 'label' => 'Disabled hour'],
                ]],
                ['fields' => [['handle' => 'year', 'enabled' => true, 'label' => 'Pick a year']]],
            ],
            'inputs' => [['fields' => [['handle' => 'day', 'enabled' => true, 'label' => 'Inactive day']]]],
        ];

        $entries = $this->typeSpecificEntries($date);
        self::assertSame([
            ['text' => 'Pick a day', 'context' => 'formie.contact.when.day.label'],
            ['text' => 'Pick a year', 'context' => 'formie.contact.when.year.label'],
        ], $entries);
    }

    public function testRecipientOptionsCaptureOnlyDisplayLabelsWithoutRoutingInContexts(): void
    {
        $recipients = new Recipients(['handle' => 'team']);
        $recipients->options = [
            ['label' => 'Sales team', 'value' => 'sales@example.test', 'id' => 'route-one'],
            ['label' => 'Service team', 'value' => 'service@example.test', 'id' => 'route-two'],
        ];

        self::assertSame([
            ['text' => 'Sales team', 'context' => 'formie.contact.team.recipient'],
            ['text' => 'Service team', 'context' => 'formie.contact.team.recipient'],
        ], $this->typeSpecificEntries($recipients));
    }

    public function testRepeaterAddRowLabelKeepsItsExistingButtonContext(): void
    {
        $repeater = new Repeater(['handle' => 'guests', 'addRowLabel' => 'Add another guest']);

        self::assertContains(
            ['text' => 'Add another guest', 'context' => 'formie.contact.guests.addLabel'],
            $this->typeSpecificEntries($repeater),
        );
    }

    /** @return array<int,array{text:string,context:string}> */
    private function typeSpecificEntries(object $field): array
    {
        $integration = new FormieIntegration();
        $method = new \ReflectionMethod($integration, 'collectFieldTypeSpecificEntries');

        return $method->invoke($integration, 'contact', $field);
    }

    public function testMultiPageButtonContextsIncludePageIndex(): void
    {
        $integration = new FormieIntegration();
        $method = new \ReflectionMethod($integration, 'buildPageButtonContext');

        self::assertSame(
            'formie.contact.page.1.button',
            $method->invoke($integration, 'contact', 1, true),
        );
    }

    public function testSinglePageButtonContextsKeepLegacyShape(): void
    {
        $integration = new FormieIntegration();
        $method = new \ReflectionMethod($integration, 'buildPageButtonContext');

        self::assertSame(
            'formie.contact.button',
            $method->invoke($integration, 'contact', 0, false),
        );
    }

    public function testDefaultContextKeysGetHashSuffixOnCollision(): void
    {
        $integration = new FormieIntegration();
        $method = new \ReflectionMethod($integration, 'buildDefaultContextKey');
        $usedKeys = [];

        $first = $method->invokeArgs($integration, [
            'File {filename} must be smaller than {filesize} MB.',
            &$usedKeys,
        ]);
        $second = $method->invokeArgs($integration, [
            'File must be smaller than {filesize} MB.',
            &$usedKeys,
        ]);

        self::assertSame('file-must-be-smaller-than-mb', $first);
        self::assertSame('file-must-be-smaller-than-mb-' . substr(md5('File must be smaller than {filesize} MB.'), 0, 8), $second);
    }

    public function testOptionContextSegmentsAreNormalized(): void
    {
        $integration = new FormieIntegration();
        $method = new \ReflectionMethod($integration, 'normalizeContextSegment');

        self::assertSame('another-one', $method->invoke($integration, 'Another One'));
        self::assertSame('anothr-test', $method->invoke($integration, 'Anothr Test'));
    }

    public function testFormFieldsPreferStableGetFieldsApi(): void
    {
        $integration = new FormieIntegration();
        $method = new \ReflectionMethod($integration, 'getFormFields');
        $field = new FormieContextFieldStub('stable');

        self::assertSame([$field], $method->invoke($integration, new FormieContextGetFieldsFormStub([$field])));
    }

    public function testFormFieldsFallBackToLegacyGetCustomFieldsApi(): void
    {
        $integration = new FormieIntegration();
        $method = new \ReflectionMethod($integration, 'getFormFields');
        $field = new FormieContextFieldStub('legacy');

        self::assertSame([$field], $method->invoke($integration, new FormieContextGetCustomFieldsFormStub([$field])));
    }
}

final class FormieContextFieldStub
{
    public function __construct(
        public string $handle,
    ) {
    }
}

final class FormieContextGetFieldsFormStub
{
    /**
     * @param array<int,FormieContextFieldStub> $fields
     */
    public function __construct(
        private array $fields,
    ) {
    }

    /**
     * @return array<int,FormieContextFieldStub>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    /**
     * @return array<int,FormieContextFieldStub>
     */
    public function getCustomFields(): array
    {
        return [new FormieContextFieldStub('legacy-should-not-be-used')];
    }
}

final class FormieContextGetCustomFieldsFormStub
{
    /**
     * @param array<int,FormieContextFieldStub> $fields
     */
    public function __construct(
        private array $fields,
    ) {
    }

    /**
     * @return array<int,FormieContextFieldStub>
     */
    public function getCustomFields(): array
    {
        return $this->fields;
    }
}
