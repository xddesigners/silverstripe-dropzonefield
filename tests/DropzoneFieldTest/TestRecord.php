<?php

namespace XD\DropzoneField\Tests\DropzoneFieldTest;

use SilverStripe\Assets\File;
use SilverStripe\Dev\TestOnly;
use SilverStripe\ORM\DataObject;

class TestRecord extends DataObject implements TestOnly
{
    private static $table_name = 'DropzoneFieldTest_Record';

    private static $many_many = [
        'Files' => File::class,
    ];
}
