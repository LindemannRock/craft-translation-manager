<?php
/**
 * Translation Manager plugin for Craft CMS 5.x
 *
 * @link      https://lindemannrock.com
 * @copyright Copyright (c) 2026 LindemannRock
 */

declare(strict_types=1);

use craft\db\Query;
use craft\fs\Local;
use craft\helpers\DateTimeHelper;
use craft\models\Volume;
use craft\queue\Queue;
use craft\services\Volumes;
use lindemannrock\translationmanager\services\BackupService;
use lindemannrock\translationmanager\services\ScheduledBackupScheduler;
use lindemannrock\translationmanager\tests\Support\TestProjectBoundary;
use lindemannrock\translationmanager\TranslationManager;
use yii\queue\ExecEvent;

require($_SERVER['TRANSLATION_MANAGER_FIXTURE_SOURCE_VENDOR_ROOT'] ?? '') . '/autoload.php';
$project = TestProjectBoundary::resolve();
require $project->projectRoot . '/bootstrap.php';
require $project->vendorRoot . '/craftcms/cms/bootstrap/console.php';

[, $directory, $boundary, $storage] = $argv;
Craft::setAlias('@translations', $directory . '/generated');
$plugin = TranslationManager::getInstance();
$plugin->getSettings()->backupSchedule = 'daily';
$plugin->getSettings()->backupPath = '@storage/' . basename($directory);
if ($storage === 'volume') {
    $volume = new Volume(['uid' => 'replay-volume', 'subpath' => 'customer']);
    $volume->setFs(new Local(['handle' => 'replayFs', 'path' => $directory . '/assets']));
    Craft::$app->set('volumes', new class($volume) extends Volumes {
        public function __construct(private Volume $volume)
        {
            parent::__construct();
        }

        public function getVolumeByUid(string $volumeUid): ?Volume
        {
            return $volumeUid === $this->volume->uid ? $this->volume : parent::getVolumeByUid($volumeUid);
        }
    });
    $plugin->getSettings()->backupVolumeUid = $volume->uid;
}
$plugin->set('backup', new class($boundary) extends BackupService {
    public function __construct(private readonly string $boundary)
    {
        parent::__construct();
    }

    protected function promoteLocalBackupDirectory(string $source, string $destination): void
    {
        $this->beforePromotion();
        parent::promoteLocalBackupDirectory($source, $destination);
        $this->afterPromotion();
    }

    protected function promoteVolumeBackupDirectory(Volume $volume, string $source, string $name): void
    {
        $this->beforePromotion();
        if (in_array($this->boundary, ['partial-promotion', 'complete-with-stage'], true)) {
            // Model an object store interrupted after copying metadata and both JSON members.
            $destination = dirname($source) . '/' . $name;
            $volume->createDirectory($destination);
            foreach (['metadata.json', 'site-translations.json', 'formie-translations.json'] as $file) {
                $volume->write($destination . '/' . $file, $volume->read($source . '/' . $file));
            }
            if ($this->boundary === 'complete-with-stage') {
                $volume->createDirectory($destination . '/php-files');
                $php = '/php-files/en_messages.php';
                $volume->write($destination . $php, $volume->read($source . $php));
            }
            exit(75);
        }
        parent::promoteVolumeBackupDirectory($volume, $source, $name);
        $this->afterPromotion();
    }

    private function beforePromotion(): void
    {
        if ($this->boundary === 'before-publication') {
            exit(75);
        }
    }

    private function afterPromotion(): void
    {
        if (in_array($this->boundary, ['after-publication', 'legacy'], true)) {
            exit(75);
        }
        if ($this->boundary === 'overlap') {
            echo "published\n";
            flush();
            fgets(STDIN);
        }
    }
});

$queue = Craft::$app->getQueue();
if (!$queue instanceof Queue) {
    throw new RuntimeException('A Craft database queue is required.');
}
$queue->on(Queue::EVENT_BEFORE_EXEC, static function(ExecEvent $event): void {
    echo "reserved {$event->id} {$event->attempt}\n";
    flush();
});
$queue->on(Queue::EVENT_AFTER_EXEC, static function(ExecEvent $event) use ($boundary): void {
    if ($event->error !== null) {
        throw $event->error;
    }
    if ($boundary === 'after-successor') {
        exit(75);
    }
});

// Bootstrap each worker before admission so bootstrap reconciliation cannot supply the successor.
echo "ready\n";
flush();
$id = trim((string)fgets(STDIN));
if ($id === 'admit') {
    $plugin->scheduledBackups->synchronize();
    $id = (string)(new Query())->select('id')->from('{{%queue}}')->where(['like', 'job', ScheduledBackupScheduler::RECURRING_OWNER])->scalar();
    if ($boundary === 'legacy') {
        $payload = (new Query())->select('job')->from('{{%queue}}')->where(['id' => $id])->scalar();
        $job = $queue->serializer->unserialize($payload);
        unset($job->occurrenceName);
        Craft::$app->getDb()->createCommand()->update('{{%queue}}', ['job' => $queue->serializer->serialize($job)], ['id' => $id])->execute();
    }
}
$row = (new Query())->from('{{%queue}}')->where(['id' => $id])->one();
if (!$row) {
    throw new RuntimeException('Missing scheduled queue row.');
}
$clock = max(time(), (int)$row['timePushed'] + (int)$row['delay'], (int)$row['timeUpdated'] + (int)$row['ttr'] + 2);
DateTimeHelper::pause(new DateTime('@' . $clock));
exit($queue->executeJob($id) ? 0 : 1);
