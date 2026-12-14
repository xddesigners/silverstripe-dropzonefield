<?php

namespace XD\DropzoneField\Model;

use SilverStripe\Assets\File;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Permission;

/**
 * A file that a visitor uploaded through a DropzoneField. Used to decide what that visitor may remove or submit,
 * and to clean up uploads whose form was never submitted.
 *
 * @property string $FieldKey Form name + field name
 * @property string $Uploader Hash of the random token in the uploader's session
 * @property bool $Submitted Whether the file was submitted with its form
 * @property int $FileID
 * @method File File()
 */
class DropzoneUpload extends DataObject
{
    private static $table_name = 'DropzoneUpload';

    private static $db = [
        'FieldKey' => 'Varchar(255)',
        'Uploader' => 'Varchar(64)',
        'Submitted' => 'Boolean',
    ];

    private static $has_one = [
        'File' => File::class,
    ];

    private static $indexes = [
        'Created' => true,
        'UploaderFieldKey' => [
            'type' => 'index',
            'columns' => ['Uploader', 'FieldKey'],
        ],
    ];

    public function canView($member = null)
    {
        return Permission::check('ADMIN', 'any', $member);
    }

    public function canEdit($member = null)
    {
        return Permission::check('ADMIN', 'any', $member);
    }

    public function canDelete($member = null)
    {
        return Permission::check('ADMIN', 'any', $member);
    }

    public function canCreate($member = null, $context = [])
    {
        return Permission::check('ADMIN', 'any', $member);
    }
}
