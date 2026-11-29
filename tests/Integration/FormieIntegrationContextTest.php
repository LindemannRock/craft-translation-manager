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
