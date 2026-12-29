# Changelog

## 1.0.1 - 2026-12-29

- Localized fields: a column mapped to another language than the default one wrote into the default language, so
  the last such column won and the other languages stayed empty. Each column now writes its own language. Finding
  objects by a localized field and matching rows by one also use the language set in the template now.
- Files on the server: templates read them only from the folders in the new `source_dirs` setting, by default
  `var/import`. Before, a template could read any file the web server can read, such as the project's `.env`.
- Downloads: source URLs and images from URLs no longer reach private, local and reserved addresses, also after a
  redirect. The new `allow_private_urls` setting allows them again, e.g. for a server in your own network.
- **Upgrading:** templates that read files outside `var/import` need their folder in `source_dirs`, and templates or
  files that download from your own network need `allow_private_urls: true`.

## 1.0.0 - 2026-12-29

- First release: import templates for data objects, built and run in the classic admin.
- Sources: uploaded files, files on the server and URLs; Excel, CSV and JSON; columns by header or position.
- Match strategies by field value, path or key, and object id; folder of new objects, object key and publishing rules.
- Operators: trim, split, combine, fixed value, default, strict number, Yes/No and date, quantity with unit, find
  object, safe key, HTML to text, translate values.
- Targets: fields (including localized fields and relations), Classification Store keys, relations found by a field,
  path or id, and assets downloaded from URLs.
- Refused rows with every problem in one message; preview of the first rows, dry runs, skipping unchanged rows.
- Background runs through Symfony Messenger in batches, sequential or parallel, with progress, cancel, run again and a
  CSV of refused rows; cron schedules through Catlyn's maintenance job.
- An Excel sheet per template with required columns, dropdowns, number checks and notes.
- Permissions to manage templates and to run imports, and per-template users and roles.
- Console commands to run imports, list, export and import templates.
- `catlyn:data-import:migrate-from-data-importer` converts Pimcore Data Importer configurations into templates.
- Extension points: match strategies, operators, targets, Excel sheet lists, Pimcore converters, and row and run events.
