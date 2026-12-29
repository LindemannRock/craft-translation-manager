<?php
/**
 * Translation Manager plugin for Craft CMS 5.x
 *
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\translationmanager\tests\Integration;

use Craft;
use lindemannrock\base\testing\IntegrationTestCase;

/**
 * @since 5.37.3
 */
final class TranslationLocaleResolutionTest extends IntegrationTestCase
{
    public function testBokmalResolvesWithoutChangingNynorsk(): void
    {
        $root = dirname(__DIR__, 2) . '/src/translations';
        $messages = require $root . '/no/translation-manager.php';
        self::assertSame($messages, require $root . '/nb/translation-manager.php');
        $key = 'Save';
        self::assertNotSame($key, $messages[$key]);

        foreach (['nb', 'nb-NO', 'no', 'no-NO'] as $language) {
            self::assertSame($messages[$key], Craft::t('translation-manager', $key, [], $language), $language);
        }
        foreach (['nn', 'nn-NO'] as $language) {
            self::assertSame($key, Craft::t('translation-manager', $key, [], $language), $language);
        }
    }
}
