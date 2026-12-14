<?php

namespace XD\DropzoneField\Services;

use SilverStripe\Assets\File;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Versioned\Versioned;
use XD\DropzoneField\Model\DropzoneUpload;

/**
 * Remembers which files a visitor uploaded through which DropzoneField, and which existing files a field showed to
 * that visitor. Only those files may be removed through the field or submitted with its form.
 */
class UploadTracker
{
    use Configurable;
    use Injectable;

    const SESSION_KEY = 'DropzoneField';

    /**
     * Seconds after which an upload that was never submitted with its form is archived. 0 keeps abandoned uploads.
     *
     * @config
     * @var int
     */
    private static $abandoned_upload_lifetime = 86400;

    /**
     * Expired upload records handled per cleanup run (cleanup runs on every upload).
     *
     * @config
     * @var int
     */
    private static $cleanup_batch_size = 25;

    /**
     * Max number of shown file IDs remembered per field in the session.
     *
     * @config
     * @var int
     */
    private static $max_remembered_files = 100;

    /**
     * Identifies the visitor by a random token kept in their session; only its hash is stored in the database.
     */
    public function getUploader(?Session $session, bool $create = false): ?string
    {
        if (!$session) {
            return null;
        }

        $token = $session->get(self::SESSION_KEY . '.uploader');
        if (!$token && $create) {
            $token = bin2hex(random_bytes(16));
            $session->set(self::SESSION_KEY . '.uploader', $token);
        }

        return $token ? hash('sha256', (string) $token) : null;
    }

    public function track(int $fileId, string $fieldKey, string $uploader): void
    {
        $record = DropzoneUpload::create();
        $record->FileID = $fileId;
        $record->FieldKey = $fieldKey;
        $record->Uploader = $uploader;
        $record->write();
    }

    /**
     * Uploads of this visitor in this field that were not submitted yet.
     */
    public function countPending(string $fieldKey, string $uploader): int
    {
        return (int) $this->uploads($fieldKey, $uploader)->filter('Submitted', false)->count();
    }

    /**
     * All tracked uploads of this visitor in this field, submitted or not.
     *
     * @return int[]
     */
    public function getUploadedIDs(string $fieldKey, string $uploader): array
    {
        return array_map('intval', $this->uploads($fieldKey, $uploader)->column('FileID'));
    }

    public function isUploadedBy(int $fileId, string $fieldKey, string $uploader): bool
    {
        return $this->uploads($fieldKey, $uploader)->filter('FileID', $fileId)->exists();
    }

    /**
     * @param int[] $fileIds
     */
    public function markSubmitted(array $fileIds, string $fieldKey, string $uploader): void
    {
        if (!$fileIds) {
            return;
        }

        $records = $this->uploads($fieldKey, $uploader)->filter([
            'FileID' => array_values($fileIds),
            'Submitted' => false,
        ]);
        foreach ($records as $record) {
            $record->Submitted = true;
            $record->write();
        }
    }

    public function forget(int $fileId, string $fieldKey, string $uploader): void
    {
        foreach ($this->uploads($fieldKey, $uploader)->filter('FileID', $fileId) as $record) {
            $record->delete();
        }
    }

    /**
     * Remember the existing files a field showed to this visitor, so they can be submitted again.
     * Stored as a string: Session never shrinks stored arrays.
     *
     * @param int[] $fileIds
     */
    public function rememberShown(?Session $session, string $fieldKey, array $fileIds): void
    {
        if (!$session || !$fileIds) {
            return;
        }

        $ids = array_merge($this->getShown($session, $fieldKey), array_map('intval', $fileIds));
        $ids = array_values(array_unique(array_filter($ids)));
        $max = max(1, (int) static::config()->get('max_remembered_files'));
        $ids = array_slice($ids, -$max);

        $session->set($this->shownKey($fieldKey), implode(',', $ids));
    }

    /**
     * @return int[]
     */
    public function getShown(?Session $session, string $fieldKey): array
    {
        if (!$session) {
            return [];
        }

        $value = $session->get($this->shownKey($fieldKey));
        if (!is_string($value) || $value === '') {
            return [];
        }

        return array_values(array_filter(array_map('intval', explode(',', $value))));
    }

    /**
     * Archive uploads that were never submitted within the lifetime and prune old records.
     *
     * @return int Number of archived files
     */
    public function collectGarbage(): int
    {
        $lifetime = (int) static::config()->get('abandoned_upload_lifetime');
        $archive = $lifetime > 0;
        if (!$archive) {
            $lifetime = 86400;
        }

        $cutoff = date('Y-m-d H:i:s', DBDatetime::now()->getTimestamp() - $lifetime);
        $records = DropzoneUpload::get()
            ->filter('Created:LessThan', $cutoff)
            ->sort('ID')
            ->limit(max(1, (int) static::config()->get('cleanup_batch_size')));

        $archived = 0;
        foreach ($records as $record) {
            if ($archive && !$record->Submitted && ($file = $this->findFile((int) $record->FileID))) {
                $this->archive($file);
                $archived++;
            }
            $record->delete();
        }

        return $archived;
    }

    /**
     * Find a file in the current reading mode, falling back to draft and live.
     */
    public function findFile(int $fileId): ?File
    {
        if ($fileId <= 0) {
            return null;
        }

        $file = File::get()->byID($fileId);
        if (!$file && File::singleton()->hasExtension(Versioned::class)) {
            $file = Versioned::get_by_stage(File::class, Versioned::DRAFT)->byID($fileId)
                ?: Versioned::get_by_stage(File::class, Versioned::LIVE)->byID($fileId);
        }

        return $file ?: null;
    }

    public function archive(File $file): void
    {
        if ($file->hasExtension(Versioned::class)) {
            $file->doArchive();
        } else {
            $file->delete();
        }
    }

    protected function uploads(string $fieldKey, string $uploader)
    {
        return DropzoneUpload::get()->filter([
            'FieldKey' => $fieldKey,
            'Uploader' => $uploader,
        ]);
    }

    protected function shownKey(string $fieldKey): string
    {
        return self::SESSION_KEY . '.shown.' . md5($fieldKey);
    }
}
