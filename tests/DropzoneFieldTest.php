<?php

namespace XD\DropzoneField\Tests;

use Psr\SimpleCache\CacheInterface;
use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Image;
use SilverStripe\Assets\Upload_Validator;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Member;
use SilverStripe\Versioned\Versioned;
use XD\DropzoneField\Forms\DropzoneField;
use XD\DropzoneField\Model\DropzoneUpload;
use XD\DropzoneField\Tests\DropzoneFieldTest\TestController;
use XD\DropzoneField\Tests\DropzoneFieldTest\TestRecord;

class DropzoneFieldTest extends FunctionalTest
{
    const PAGE = 'DropzoneFieldTestController';

    const FORM = 'DropzoneFieldTestController/Form';

    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        TestRecord::class,
    ];

    protected static $extra_controllers = [
        TestController::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        TestAssetStore::activate('DropzoneFieldTest');
        Config::modify()->set(Upload_Validator::class, 'use_is_uploaded_file', false);
        Config::modify()->set(DropzoneField::class, 'rate_limit_attempts', 0);
        Injector::inst()->get(CacheInterface::class . '.RateLimiter')->clear();

        TestController::$submitted = null;
        TestController::$recordID = 0;
    }

    protected function tearDown(): void
    {
        TestAssetStore::reset();
        DBDatetime::clear_mock_now();

        parent::tearDown();
    }

    public function testVisitorCanRemoveOwnUploadOnly()
    {
        $this->get(self::PAGE);
        $id = $this->upload();
        $this->assertNotNull($this->findFile($id));

        $uploader = $this->newVisitor();
        $this->get(self::PAGE);
        $this->assertSame(403, $this->remove($id)->getStatusCode());
        $this->assertNotNull($this->findFile($id), 'Another visitor must not remove the upload');

        $this->newVisitor($uploader);
        $this->assertSame(200, $this->remove($id)->getStatusCode());
        $this->assertNull($this->findFile($id), 'The uploader can remove their own upload');
        $this->assertSame(0, DropzoneUpload::get()->filter('FileID', $id)->count());
    }

    /**
     * Versions before 1.2.4 archived any image on the site for anyone who could open the form.
     */
    public function testArbitraryFileCannotBeRemoved()
    {
        $file = $this->createFile('foreign.txt');
        $image = $this->createFile('foreign.png', 0, Image::class);

        $this->get(self::PAGE);
        $this->assertSame(403, $this->remove($image->ID)->getStatusCode());
        $this->assertSame(403, $this->remove($file->ID)->getStatusCode());

        $member = $this->createMember('member@example.com');
        $this->logInAs($member);
        $this->get(self::PAGE);
        $this->assertSame(403, $this->remove($image->ID)->getStatusCode());
        $this->assertSame(403, $this->remove($file->ID)->getStatusCode());

        $this->assertNotNull($this->findFile($file->ID));
        $this->assertNotNull($this->findFile($image->ID));
    }

    public function testOwnerCanRemoveShownFileOnly()
    {
        $owner = $this->createMember('owner@example.com');
        $file = $this->createFile('mine.txt', $owner->ID);

        // Not shown by the field: refused, even for the owner
        $this->logInAs($owner);
        $this->get(self::PAGE);
        $this->assertSame(403, $this->remove($file->ID)->getStatusCode());

        $this->attachToRecord($file);

        // Shown, but the visitor is not the owner
        $this->newVisitor();
        $this->get(self::PAGE);
        $this->assertSame(403, $this->remove($file->ID)->getStatusCode());
        $this->assertNotNull($this->findFile($file->ID));

        // Shown to the owner
        $this->newVisitor();
        $this->logInAs($owner);
        $this->get(self::PAGE);
        $this->assertSame(200, $this->remove($file->ID)->getStatusCode());
        $this->assertNull($this->findFile($file->ID));
    }

    public function testSubmittedFilesAreLimitedToOwnUploads()
    {
        $foreign = $this->createFile('foreign.txt');

        $this->get(self::PAGE);
        $own = $this->upload();
        $this->submit([$own, $foreign->ID]);

        $this->assertSame([$own], TestController::$submitted);
        $this->assertTrue((bool) DropzoneUpload::get()->filter('FileID', $own)->first()->Submitted);
    }

    public function testShownFilesCanBeSubmittedAgain()
    {
        $existing = $this->createFile('existing.txt');
        $this->attachToRecord($existing);

        $this->get(self::PAGE);
        $this->submit([$existing->ID]);
        $this->assertSame([(int) $existing->ID], TestController::$submitted);

        // A visitor who was never shown the file can not submit it
        $this->newVisitor();
        TestController::$recordID = 0;
        $this->get(self::PAGE);
        $this->submit([$existing->ID]);
        $this->assertSame([], TestController::$submitted);
    }

    public function testEmptySubmissionClearsTheField()
    {
        $existing = $this->createFile('existing.txt');
        $this->attachToRecord($existing);

        $this->get(self::PAGE);
        $this->submit([]);
        $this->assertSame([], TestController::$submitted);
    }

    public function testExistingFilesAreRenderedForTheScript()
    {
        $existing = $this->createFile('existing.txt');
        $this->attachToRecord($existing);

        $body = (string) $this->get(self::PAGE)->getBody();
        $document = new \DOMDocument();
        @$document->loadHTML($body);
        $inputs = (new \DOMXPath($document))->query('//input[@type="file"]');
        $this->assertSame(1, $inputs->length);
        /** @var \DOMElement $input */
        $input = $inputs->item(0);

        $files = json_decode($input->getAttribute('data-dropzone-files'), true);
        $this->assertSame((int) $existing->ID, $files[0]['id']);
        $this->assertSame('existing.txt', $files[0]['name']);
        $this->assertSame('Files', $input->getAttribute('data-dropzone-name'));

        $config = json_decode($input->getAttribute('dropzone-config'), true);
        $this->assertSame('Upload', $config['paramName']);
        $this->assertStringEndsWith('/field/Files/remove', $config['removeUrl']);
    }

    public function testPendingUploadsAreLimited()
    {
        Config::modify()->set(DropzoneField::class, 'max_pending_uploads', 2);

        $this->get(self::PAGE);
        $this->upload();
        $this->upload();
        $response = $this->postUpload();
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(2, DropzoneUpload::get()->count());
    }

    public function testUploadsAreRateLimited()
    {
        Config::modify()->set(DropzoneField::class, 'rate_limit_attempts', 2);

        $this->get(self::PAGE);
        $this->upload();
        $this->upload();
        $this->assertSame(429, $this->postUpload()->getStatusCode());
    }

    public function testLoginCanBeRequired()
    {
        Config::modify()->set(DropzoneField::class, 'require_login', true);

        $this->get(self::PAGE);
        $this->assertSame(403, $this->postUpload()->getStatusCode());

        $this->logInAs($this->createMember('member@example.com'));
        $this->get(self::PAGE);
        $this->upload();
    }

    public function testAbandonedUploadsAreArchived()
    {
        DBDatetime::set_mock_now('2026-01-01 10:00:00');
        $this->get(self::PAGE);
        $abandoned = $this->upload();
        $submitted = $this->upload();
        $this->submit([$submitted]);

        DBDatetime::set_mock_now('2026-01-03 10:00:00');
        $this->get(self::PAGE);
        $this->upload();

        $this->assertNull($this->findFile($abandoned), 'An upload that was never submitted is archived');
        $this->assertNotNull($this->findFile($submitted), 'A submitted upload is kept');
        $this->assertSame(0, DropzoneUpload::get()->filter('FileID', [$abandoned, $submitted])->count());
    }

    /**
     * Continue as another (logged-out) visitor, or as the one whose session data is given. Swapping TestSession
     * objects instead would unbalance the controller stack.
     *
     * @return array The previous visitor's session data
     */
    protected function newVisitor(array $sessionData = []): array
    {
        // Deep copy: Session keeps references inside its data array, which clearAll() would null in a plain copy.
        $previous = unserialize(serialize((array) $this->session()->getAll()));
        $this->logOut();
        $session = $this->session();
        $session->clearAll();
        foreach ($sessionData as $key => $value) {
            $session->set($key, $value);
        }

        return $previous;
    }

    protected function upload(): int
    {
        $response = $this->postUpload();
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = json_decode((string) $response->getBody(), true);

        return (int) $data[0]['id'];
    }

    protected function postUpload(): HTTPResponse
    {
        $tmp = tempnam(sys_get_temp_dir(), 'dropzone');
        file_put_contents($tmp, 'dropzone test ' . uniqid());

        return $this->post(self::FORM . '/field/Files/upload', [
            'Upload' => [
                'name' => uniqid('upload') . '.txt',
                'type' => 'text/plain',
                'tmp_name' => $tmp,
                'error' => UPLOAD_ERR_OK,
                'size' => filesize($tmp),
            ],
        ]);
    }

    protected function remove(int $fileId): HTTPResponse
    {
        return $this->post(self::FORM . '/field/Files/remove', [], null, null, json_encode(['fileId' => $fileId]));
    }

    protected function submit(array $fileIds): HTTPResponse
    {
        return $this->post(self::FORM, [
            'Files' => ['Files' => array_merge([''], $fileIds)],
            'action_doSubmit' => 'Submit',
        ]);
    }

    protected function createFile(string $name, int $ownerId = 0, string $class = File::class): File
    {
        $content = $class === Image::class
            ? base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==')
            : 'content of ' . $name;
        $file = $class::create();
        $file->setFromString($content, $name);
        $file->OwnerID = $ownerId;
        $file->write();
        $file->publishSingle();

        return $file;
    }

    protected function createMember(string $email): Member
    {
        $member = Member::create();
        $member->Email = $email;
        $member->write();

        return $member;
    }

    protected function attachToRecord(File $file): void
    {
        $record = TestRecord::create();
        $record->write();
        $record->Files()->add($file);
        TestController::$recordID = (int) $record->ID;
    }

    protected function findFile(int $id): ?File
    {
        $file = Versioned::get_by_stage(File::class, Versioned::DRAFT)->byID($id)
            ?: Versioned::get_by_stage(File::class, Versioned::LIVE)->byID($id);

        return $file ?: null;
    }
}
