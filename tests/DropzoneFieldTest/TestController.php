<?php

namespace XD\DropzoneField\Tests\DropzoneFieldTest;

use SilverStripe\Control\Controller;
use SilverStripe\Dev\TestOnly;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\FormAction;
use XD\DropzoneField\Forms\DropzoneField;

class TestController extends Controller implements TestOnly
{
    private static $url_segment = 'DropzoneFieldTestController';

    private static $allowed_actions = [
        'Form',
    ];

    /**
     * @var int[]|null File IDs the form handler received
     */
    public static $submitted = null;

    /**
     * @var int Record to show in the form (only when rendering it, like most front-end forms)
     */
    public static $recordID = 0;

    public function index()
    {
        return $this->Form()->forTemplate();
    }

    public function Form()
    {
        $field = DropzoneField::create('Files', 'Files');
        $field->setIsMultiUpload(true);
        $field->setFolderName('dropzone-test');

        $form = Form::create(
            $this,
            'Form',
            FieldList::create($field),
            FieldList::create(FormAction::create('doSubmit', 'Submit'))
        );

        if (static::$recordID && !$this->getRequest()->isPOST()) {
            $form->loadDataFrom(TestRecord::get()->byID(static::$recordID));
        }

        return $form;
    }

    public function doSubmit($data, Form $form)
    {
        static::$submitted = array_values(array_map('intval', (array) $form->Fields()->dataFieldByName('Files')->getItemIDs()));
        return 'submitted';
    }
}
