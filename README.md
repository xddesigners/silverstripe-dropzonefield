# Silverstripe Dropzone Field

A [Dropzone.js](https://www.dropzone.dev/) upload field for front-end forms in Silverstripe CMS 4, 5 and 6.

![Dropzone field](https://github.com/xddesigners/silverstripe-dropzonefield/blob/master/preview.jpg)

## Installation

```bash
composer require xddesigners/silverstripe-dropzonefield
```

Run `dev/build?flush=all` after installing or upgrading: the field keeps track of uploads in a `DropzoneUpload` table.

## Usage

```php
use XD\DropzoneField\Forms\DropzoneField;

DropzoneField::create('Image', _t(__CLASS__ . '.Image', 'Profile image'), $this->Image())
    ->setFolderName('profile')
    ->setIsMultiUpload(false)
    ->setAllowedFileCategories('image/supported')
    ->setAddRemoveLinks(true);
```

`DropzoneField` extends the asset-admin `UploadField`, so `setFolderName()`, `setAllowedExtensions()`,
`setAllowedFileCategories()`, `setAllowedMaxFileNumber()` and `getValidator()->setAllowedMaxFileSize()` work as usual.
The allowed extensions are passed on to Dropzone, so wrong file types are refused before they are uploaded.

Extra [Dropzone options](https://docs.dropzone.dev/configuration/basics/configuration-options) can be added with
`addDropzoneConfig('thumbnailWidth', 200)`. The upload and remove URLs, the CSRF header, `paramName`, `maxFiles` and
`maxFilesize` always come from the field.

## Security

The field is meant for front-end forms, often used by visitors who are not logged in. It protects the site like this:

- **Uploads are tracked per visitor.** Every upload is linked to the visitor's session and the field. A visitor can
  only remove files they uploaded through that field, or an existing file the field showed them that they own (or may
  archive). Any other file ID is refused.
- **Submitted file IDs are checked.** A submitted form only accepts the field's current files, files the visitor
  uploaded through the field and existing files the field showed them. Other IDs are dropped, so a visitor can't attach
  someone else's file to their submission.
- **Uploads are limited.** Per IP address (`rate_limit_attempts` per `rate_limit_decay` minutes, over all Dropzone
  fields) and per visitor and field (`max_pending_uploads` files waiting for the form to be submitted).
- **Abandoned uploads are cleaned up.** Uploads whose form was never submitted are archived after
  `abandoned_upload_lifetime` seconds (default 24 hours). The cleanup runs on every upload, no cron job needed.
- **Login can be required** with `require_login` (or `->setRequireLogin(true)` per field).

What you still decide per form:

- **Restrict the file types.** Without restrictions, Silverstripe's full `File.allowed_extensions` list applies
  (documents, archives, audio, video). Use `setAllowedFileCategories('image/supported')` or `setAllowedExtensions()`.
- **Files uploaded on the front end are published** (they are written in the live stage) and reachable by URL. Don't use
  the field for confidential documents, or move them to a protected folder in your form handler.
- **Read the files from the field, not from the raw request.** In a form handler, use
  `$form->Fields()->dataFieldByName('Image')->getItemIDs()` (or `$form->saveInto($record)`), never
  `$data['Image']['Files']`: only the field's value is checked.

## Configuration

```yaml
XD\DropzoneField\Forms\DropzoneField:
  include_scripts_in_template: true # false: include client/dist yourself
  require_login: false
  rate_limit_attempts: 100 # 0 disables the IP rate limit
  rate_limit_decay: 10 # minutes
  max_pending_uploads: 20 # raised to twice the field's max file number when that is higher

XD\DropzoneField\Services\UploadTracker:
  abandoned_upload_lifetime: 86400 # seconds; 0 keeps abandoned uploads
  cleanup_batch_size: 25
```

All texts are translated in English, Dutch, German, French, Spanish and Italian (`lang/`).

## JavaScript

The script initialises every `.dropzone-field` on the page. For forms added later (AJAX, modals), call
`window.SSDropzoneField.init(container)`. The Dropzone instance is available as `holderElement.dropzone`.

## Development

```bash
npm ci
npm run build   # esbuild + sass into client/dist
```

Tests run on CMS 4, 5 and 6 in CI (`.github/workflows/ci.yml`). Locally, require the module in a project with
`silverstripe/sqlite3` and run:

```bash
vendor/bin/phpunit --bootstrap vendor/silverstripe/framework/tests/bootstrap.php vendor/xddesigners/silverstripe-dropzonefield/tests
```

## Maintainers

- [Bram de Leeuw](https://www.twitter.com/bramdeleeuw)
- [XD designers](https://www.xd.nl/)
