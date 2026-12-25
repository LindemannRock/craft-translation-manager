<?php
/**
 * LindemannRock Translation Manager
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

namespace lindemannrock\translationmanager\tests\Integration;

use Craft;
use craft\web\Request;
use craft\web\Response;
use lindemannrock\translationmanager\controllers\ExportController;
use lindemannrock\translationmanager\records\TranslationRecord;
use lindemannrock\translationmanager\tests\TestCase;
use lindemannrock\translationmanager\TranslationManager;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;

/**
 * @since 5.38.0
 */
final class TranslationWorkbookTest extends TestCase
{
    public function testFilteredAndSelectedDownloadsKeepKeysValuesAndContext(): void
    {
        $site = Craft::$app->getSites()->getPrimarySite();
        $record = new TranslationRecord();
        $record->source = $this->nextTestMarker(self::MARKER, 'source');
        $record->sourceHash = md5($record->source);
        $record->translationKey = '12345';
        $record->translation = '12.00';
        $record->context = '1E5';
        $record->category = 'messages';
        $record->siteId = $site->id;
        $record->language = $site->language;
        $record->status = 'translated';
        self::assertTrue($record->save(false));

        foreach (['actionIndex' => ['search' => $record->translationKey], 'actionSelected' => ['ids' => [$record->id]]] as $method => $params) {
            $rows = $this->download(
                $params,
                static fn() => (new ExportController('export', TranslationManager::$plugin))->$method(),
            );
            self::assertCount(2, $rows);
            self::assertSame('12345', $rows[1][0]);
            self::assertSame('12.00', $rows[1][1]);
            self::assertSame('1E5', $rows[1][4]);
        }
    }

    private function download(array $params, callable $action): array
    {
        $app = Craft::$app;
        $request = $app->getRequest();
        $response = $app->getResponse();
        $post = new class() extends Request {
            public function getIsPost(): bool
            {
                return true;
            }
        };
        $post->setBodyParams($params + ['format' => 'xlsx', 'dateRange' => 'all']);
        try {
            $app->set('request', $post);
            $app->set('response', new Response());
            $bytes = $action()->content;
        } finally {
            $app->set('request', $request);
            $app->set('response', $response);
        }

        $path = $this->createTrackedTempDirectory('workbook-') . '/export.xlsx';
        self::assertSame(strlen($bytes), file_put_contents($path, $bytes));
        $book = (new Xlsx())->load($path);
        try {
            return $book->getActiveSheet()->toArray(null, false, false);
        } finally {
            $book->disconnectWorksheets();
        }
    }
}
