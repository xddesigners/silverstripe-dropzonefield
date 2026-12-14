<?php

namespace XD\DropzoneField\Forms;

use SilverStripe\AssetAdmin\Forms\UploadField;
use SilverStripe\Assets\File;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\Session;
use SilverStripe\Core\Cache\RateLimiter;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Security\Security;
use XD\DropzoneField\Services\UploadTracker;

/**
 * A DropzoneJS upload field for front-end forms.
 *
 * Every upload is tracked per visitor (session) and field. A visitor can only remove files they uploaded through the
 * field, or existing files the field showed them that they own, and a submitted form only accepts those file IDs.
 *
 * @author Bram de Leeuw
 */
class DropzoneField extends UploadField
{
    /**
     * @config
     * @var bool
     */
    private static $include_scripts_in_template = true;

    /**
     * Only logged-in members may upload. Override per field with setRequireLogin().
     *
     * @config
     * @var bool
     */
    private static $require_login = false;

    /**
     * Uploads allowed per IP address within rate_limit_decay minutes, over all Dropzone fields. 0 disables the limit.
     *
     * @config
     * @var int
     */
    private static $rate_limit_attempts = 100;

    /**
     * @config
     * @var int Minutes
     */
    private static $rate_limit_decay = 10;

    /**
     * Max uploads a visitor can have waiting (uploaded, form not submitted yet) per field. Raised to twice the
     * field's max file number when that is higher.
     *
     * @config
     * @var int
     */
    private static $max_pending_uploads = 20;

    // 'upload' again: this class overrides it, and allowed_actions are checked on the class defining the method.
    private static $allowed_actions = [
        'upload',
        'remove',
    ];

    /**
     * Extra DropzoneJS options. The upload/remove URLs, CSRF header, paramName, maxFiles and maxFilesize always come
     * from the field itself.
     *
     * @var array
     */
    protected $dropzoneConfig = [
        'paramName' => 'Upload',
    ];

    /**
     * @var bool|null
     */
    protected $requireLogin = null;

    public function __construct($name, $title = null, $items = null)
    {
        if ($items && !static::isList($items)) {
            $listClass = class_exists('SilverStripe\\Model\\List\\ArrayList')
                ? 'SilverStripe\\Model\\List\\ArrayList'
                : 'SilverStripe\\ORM\\ArrayList';
            $items = $listClass::create(is_array($items) ? $items : [$items]);
        }

        parent::__construct($name, $title, $items);
    }

    public function upload(HTTPRequest $request)
    {
        if ($this->isDisabled() || $this->isReadonly()) {
            return $this->httpError(403);
        }

        $form = $this->getForm();
        if (!$form || !$form->getSecurityToken()->checkRequest($request)) {
            return $this->httpError(400);
        }

        if ($this->getRequireLogin() && !Security::getCurrentUser()) {
            return $this->errorResponse(403, _t(__CLASS__ . '.LoginRequired', 'Please log in to upload files.'));
        }

        if (!$this->hitRateLimit($request)) {
            return $this->errorResponse(
                429,
                _t(__CLASS__ . '.TooManyUploads', 'Too many uploads, please try again in a few minutes.')
            );
        }

        $tracker = UploadTracker::singleton();
        $fieldKey = $this->getUploadFieldKey();
        $uploader = $tracker->getUploader($request->getSession(), true);
        if (!$uploader) {
            return $this->httpError(400);
        }

        if ($tracker->countPending($fieldKey, $uploader) >= $this->getMaxPendingUploads()) {
            return $this->errorResponse(
                400,
                _t(__CLASS__ . '.MaxFilesExceeded', 'You can not upload any more files.')
            );
        }

        $tracker->collectGarbage();

        $response = parent::upload($request);
        if ($response instanceof HTTPResponse && $response->getStatusCode() === 200) {
            $result = json_decode((string) $response->getBody(), true);
            $fileId = isset($result[0]['id']) ? (int) $result[0]['id'] : 0;
            if ($fileId > 0) {
                $tracker->track($fileId, $fieldKey, $uploader);
            }
        }

        return $response;
    }

    /**
     * Remove a file from the field: a file the visitor uploaded here, or an existing file this field showed them
     * that they own (or may archive). Anything else is refused.
     */
    public function remove(HTTPRequest $request)
    {
        if ($this->isDisabled() || $this->isReadonly()) {
            return $this->httpError(403);
        }

        $form = $this->getForm();
        if (!$form || !$form->getSecurityToken()->checkRequest($request)) {
            return $this->httpError(400);
        }

        $body = json_decode((string) $request->getBody(), true);
        $fileId = is_array($body) && isset($body['fileId']) && is_scalar($body['fileId']) ? (int) $body['fileId'] : 0;
        if ($fileId <= 0) {
            return $this->httpError(400);
        }

        $tracker = UploadTracker::singleton();
        $session = $request->getSession();
        $fieldKey = $this->getUploadFieldKey();
        $uploader = $tracker->getUploader($session);

        if ($uploader && $tracker->isUploadedBy($fileId, $fieldKey, $uploader)) {
            if ($file = $tracker->findFile($fileId)) {
                $tracker->archive($file);
            }
            $tracker->forget($fileId, $fieldKey, $uploader);
            return $this->jsonResponse(['removedFile' => $fileId]);
        }

        if (in_array($fileId, $tracker->getShown($session, $fieldKey), true)) {
            $file = $tracker->findFile($fileId);
            if ($file && $this->canRemoveExistingFile($file)) {
                $tracker->archive($file);
                return $this->jsonResponse(['removedFile' => $fileId]);
            }
        }

        return $this->httpError(403);
    }

    /**
     * Submitted file IDs are limited to the field's current files, files this visitor uploaded through this field and
     * existing files the field showed them. Without this a visitor could attach any file on the site by its ID.
     */
    public function setValue($value, $record = null)
    {
        if (is_array($value) && array_key_exists('Files', $value)) {
            $value['Files'] = $this->filterSubmittedFileIDs($value['Files']);
        }

        return parent::setValue($value, $record);
    }

    public function setAddRemoveLinks(bool $bool)
    {
        $this->addDropzoneConfig('addRemoveLinks', $bool);
        return $this;
    }

    public function setRequireLogin(bool $bool)
    {
        $this->requireLogin = $bool;
        return $this;
    }

    public function getRequireLogin(): bool
    {
        if ($this->requireLogin !== null) {
            return $this->requireLogin;
        }

        return (bool) static::config()->get('require_login');
    }

    public function getMaxPendingUploads(): int
    {
        $max = max(1, (int) static::config()->get('max_pending_uploads'));
        $maxFiles = $this->getIsMultiUpload() ? (int) $this->getAllowedMaxFileNumber() : 1;

        return max($max, $maxFiles * 2);
    }

    public function Type()
    {
        return 'dropzone-field';
    }

    /**
     * Key that identifies this field in the upload tracker.
     */
    public function getUploadFieldKey(): string
    {
        $form = $this->getForm();
        return ($form ? $form->getName() : '') . '.' . $this->getName();
    }

    public function getDropzoneConfig()
    {
        $config = array_replace_recursive($this->getDefaultDropzoneConfig(), $this->dropzoneConfig);

        $maxFileSize = (int) $this->getAllowedMaxFileSize();
        if ($maxFileSize > 0) {
            $config['maxFilesize'] = $maxFileSize / 1024 / 1024;
        }
        $config['maxFiles'] = $this->getIsMultiUpload() ? $this->getAllowedMaxFileNumber() : 1;
        $config['paramName'] = 'Upload';
        $config['url'] = $this->Link('upload');
        $config['removeUrl'] = $this->Link('remove');

        $headers = isset($config['headers']) && is_array($config['headers']) ? $config['headers'] : [];
        if ($form = $this->getForm()) {
            $token = $form->getSecurityToken();
            $headers['X-' . $token->getName()] = $token->getValue();
        }
        $config['headers'] = $headers;

        return json_encode($config);
    }

    public function addDropzoneConfig($key, $value)
    {
        $this->dropzoneConfig[$key] = $value;
        return $this;
    }

    public function getAttributes()
    {
        $attributes = parent::getAttributes();

        if ($this->getForm()) {
            $attributes['dropzone-config'] = $this->getDropzoneConfig();
        }
        $attributes['data-dropzone-name'] = $this->getName();
        $attributes['data-dropzone-files'] = json_encode($this->getExistingFilesData());

        return $attributes;
    }

    public function getIncludeScripts()
    {
        return static::config()->get('include_scripts_in_template');
    }

    /**
     * The field's current files for the client, remembered as "shown" so this visitor may submit them again.
     */
    protected function getExistingFilesData(): array
    {
        $files = [];
        foreach ($this->getItems() as $file) {
            if ($file instanceof File && $file->isInDB()) {
                $files[(int) $file->ID] = $file;
            }
        }

        if (!$files) {
            return [];
        }

        UploadTracker::singleton()->rememberShown(
            $this->getRequestSession(),
            $this->getUploadFieldKey(),
            array_keys($files)
        );

        $thumbnails = [];
        $encodedItems = method_exists($this, 'getEncodedItems') ? $this->getEncodedItems() : [];
        foreach ($encodedItems as $item) {
            if (isset($item['id'])) {
                $thumbnails[(int) $item['id']] = isset($item['thumbnail']) ? $item['thumbnail'] : null;
            }
        }

        $data = [];
        foreach ($files as $id => $file) {
            $thumbnail = null;
            if ($file->getIsImage()) {
                $thumbnail = !empty($thumbnails[$id]) ? $thumbnails[$id] : $file->getURL();
            }
            $data[] = [
                'id' => $id,
                'name' => $file->Name,
                'size' => (int) $file->getAbsoluteSize(),
                'thumbnail' => $thumbnail,
            ];
        }

        return $data;
    }

    protected function getDefaultDropzoneConfig(): array
    {
        $config = [
            // One upload at a time: parallel uploads into the same folder can race in the asset store
            // ("Unable to delete directory") and fail at random.
            'parallelUploads' => 1,
            'dictDefaultMessage' => _t(__CLASS__ . '.DZMessage', 'Drop files here to upload'),
            'dictFallbackMessage' => _t(
                __CLASS__ . '.FallbackMessage',
                'Your browser does not support drag and drop file uploads.'
            ),
            'dictFallbackText' => _t(
                __CLASS__ . '.FallbackText',
                'Please use the fallback form below to upload your files.'
            ),
            'dictFileTooBig' => _t(
                __CLASS__ . '.FileTooBig',
                'File is too big ({{filesize}} MiB). Max file size: {{maxFilesize}} MiB.'
            ),
            'dictInvalidFileType' => _t(__CLASS__ . '.InvalidFileType', 'You can not upload files of this type.'),
            'dictResponseError' => _t(__CLASS__ . '.ResponseError', 'Upload failed (error {{statusCode}}).'),
            'dictCancelUpload' => _t(__CLASS__ . '.CancelUpload', 'Cancel upload'),
            'dictUploadCanceled' => _t(__CLASS__ . '.UploadCanceled', 'Upload canceled.'),
            'dictCancelUploadConfirmation' => _t(
                __CLASS__ . '.CancelUploadConfirmation',
                'Are you sure you want to cancel this upload?'
            ),
            'dictRemoveFile' => _t(__CLASS__ . '.RemoveFile', 'Remove file'),
            'dictMaxFilesExceeded' => _t(__CLASS__ . '.MaxFilesExceeded', 'You can not upload any more files.'),
        ];

        $extensions = array_filter((array) $this->getAllowedExtensions(), function ($extension) {
            return is_string($extension) && trim($extension, '. ') !== '';
        });
        if ($extensions) {
            $config['acceptedFiles'] = implode(',', array_map(function ($extension) {
                return '.' . strtolower(trim($extension, '. '));
            }, $extensions));
        }

        return $config;
    }

    /**
     * @param mixed $ids
     * @return int[]
     */
    protected function filterSubmittedFileIDs($ids): array
    {
        $ids = array_filter((array) $ids, 'is_scalar');
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return [];
        }

        $tracker = UploadTracker::singleton();
        $session = $this->getRequestSession();
        $fieldKey = $this->getUploadFieldKey();
        $uploader = $tracker->getUploader($session);
        $uploaded = $uploader ? $tracker->getUploadedIDs($fieldKey, $uploader) : [];

        $allowed = array_map('intval', array_merge(
            (array) $this->getItemIDs(),
            $uploaded,
            $tracker->getShown($session, $fieldKey)
        ));
        $ids = array_values(array_intersect($ids, $allowed));

        if ($uploader && $uploaded) {
            $tracker->markSubmitted(array_values(array_intersect($ids, $uploaded)), $fieldKey, $uploader);
        }

        return $ids;
    }

    protected function canRemoveExistingFile(File $file): bool
    {
        $member = Security::getCurrentUser();
        if (!$member) {
            return false;
        }

        if ((int) $file->OwnerID > 0 && (int) $file->OwnerID === (int) $member->ID) {
            return true;
        }

        return $file->hasMethod('canArchive') ? (bool) $file->canArchive($member) : (bool) $file->canDelete($member);
    }

    protected function hitRateLimit(HTTPRequest $request): bool
    {
        $attempts = (int) static::config()->get('rate_limit_attempts');
        if ($attempts <= 0) {
            return true;
        }

        /** @var RateLimiter $limiter */
        $limiter = Injector::inst()->createWithArgs(RateLimiter::class, [
            'dropzonefield-upload-' . md5((string) $request->getIP()),
            $attempts,
            max(1, (int) static::config()->get('rate_limit_decay')),
        ]);
        if (!$limiter->canAccess()) {
            return false;
        }
        $limiter->hit();

        return true;
    }

    protected function getRequestSession(): ?Session
    {
        $controller = null;
        $form = $this->getForm();
        if ($form && $form->getController()) {
            $controller = $form->getController();
        } elseif (method_exists(Controller::class, 'has_curr')) {
            $controller = Controller::has_curr() ? Controller::curr() : null;
        } else {
            $controller = Controller::curr();
        }

        try {
            $request = $controller ? $controller->getRequest() : null;
            return $request ? $request->getSession() : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected function errorResponse(int $status, string $message): HTTPResponse
    {
        return $this->jsonResponse(['message' => ['type' => 'error', 'value' => $message]], $status);
    }

    protected function jsonResponse(array $data, int $status = 200): HTTPResponse
    {
        return (new HTTPResponse(json_encode($data), $status))
            ->addHeader('Content-Type', 'application/json');
    }

    protected static function isList($items): bool
    {
        // Class names as strings: "List" is a reserved word in namespaces before PHP 8 (SS4 sites).
        return is_a($items, 'SilverStripe\\ORM\\SS_List') || is_a($items, 'SilverStripe\\Model\\List\\SS_List');
    }
}
