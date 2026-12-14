# Changelog

## 1.3.0

Security hardening, Dropzone 6 and a new build setup. Drop-in for CMS 4, 5 and 6; run `dev/build?flush=all` after
upgrading (new `DropzoneUpload` table).

### Security
- Uploads are tracked per visitor (session) and field. `remove` only removes the visitor's own uploads, or existing
  files the field showed them that they own or may archive. Works for any file type and for visitors who are not
  logged in.
- Submitted file IDs are limited to the field's current files, the visitor's own uploads and the files the field
  showed them. Before, any viewable file could be attached to a submission by its ID.
- Upload limits: rate limit per IP address and a maximum of pending uploads per visitor and field.
- Uploads whose form is never submitted are archived after 24 hours.
- Optional `require_login`.
- The build tooling (laravel-mix, webpack, babel, node-sass) is replaced by esbuild + sass. This removes all of the
  build-only Dependabot alerts; none of those packages were ever shipped to sites.

### Fixed
- CMS 6: the field did nothing, because the script needed `data-schema`/`data-state` attributes that asset-admin 3 no
  longer renders. The field now renders its own `data-dropzone-name`/`data-dropzone-files`.
- A removed file was still submitted with the form; removing all files now clears the field when the form is saved.
- Single file fields: a new upload replaces the current file once it is uploaded.
- All existing files are shown in multi-file fields (only the first was).
- Upload errors show the server's message instead of "[object Object]".
- Uploads run one at a time: parallel uploads into one folder could fail with "Unable to delete directory".
- `composer.json` now requires `silverstripe/asset-admin`.

### Changed
- Dropzone 5.9.3 → 6.3.5 (maintained again). Internet Explorer is no longer supported. The script is 40 KB instead of
  137 KB.
- Allowed extensions are passed to Dropzone (`acceptedFiles`), so wrong file types are refused before uploading.
- All Dropzone texts are translatable; translations for en, nl, de, fr, es and it.
- New `window.SSDropzoneField.init(container)` for forms added after page load.

## 1.2.4

### Security
- `remove` only allowed for the file's owner or a member who may archive it. In 1.2.2 and 1.2.3 anyone who could open
  a form with the field could archive any image on the site.
