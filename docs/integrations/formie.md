# Formie integration

Translate your [Formie](https://verbb.io/craft-plugins/formie/features) forms without leaving Translation Manager. Field labels, options, buttons, subfields, and messages are captured automatically as you build and edit forms, then translated in the Control Panel and served to the frontend through your chosen runtime source.

## What you'll use it for

- Localizing Formie forms for a multi-language site
- Capturing form text automatically as editors change fields, options, and buttons
- Keeping form translations in the same list as the rest of your site copy

## Turn it on

Enable Formie integration under **Translation Manager → Settings → Integrations** → **Enable Formie Integration**. Once it's on, saving a form captures its translatable strings into the `formie` category.

On Formie 3.1.14 and later in the 3.x line, the stock templates look up authored form text in the `formie` translation category.

On Formie 4, the default server-rendered form uses the active Craft site's catalog for field labels, instructions, placeholders, authored choices, table headings, and page and button wording. A translated choice keeps its original submitted value. Recipients fields also keep their signed routing values. When a visitor submits the form, custom field validation messages, the general error banner, and the success message use the same catalog. Translate an English phrase once to share it across forms. Keep formatting and Formie placeholders such as `{label}` or `{field:answer}` in the translation so Formie can insert the current label or submitted answer.

Explicit wording set in Formie for that site takes precedence for each property. When a translation is missing, Formie uses its usual wording. English source forms and submitted values remain available as authored and entered. Migrated confirmation and error messages can use existing catalog entries keyed by the original paragraph HTML.

See [Integrations overview](overview.md) for the shared provider lifecycle, permissions, generation, maintenance, and import/export behavior.

## How it works

Formie strings are captured automatically when you:

- Create or edit forms
- Add or modify fields
- Change field labels, instructions, placeholders, or error messages
- Modify button text
- Add or change dropdown, radio, or checkbox options
- Configure subfield labels (Address, Name, Date fields)
- Set up table columns, repeater buttons, or heading text

Captured strings are stored under the `formie` category. When a template looks up text in this category, the lookup uses the selected **Runtime Translation Source**:

- `php-files` — Formie values come from `translations/{language}/formie.php`.
- `database` — Formie values come only from translated Translation Manager rows.
- `hybrid` — database rows override PHP-file values, and PHP files fill gaps when no database row exists.

For split-runtime or edge hosting, use `hybrid` so translated rows are read from the database while committed or generated `formie.php` files remain available as fallback.

## Supported field types

### Standard fields

SingleLineText, MultiLineText, Email, Number, Phone, Password, etc. — captures label, placeholder, instructions, and error message.

### Options fields

Dropdown, Radio, Checkboxes, Categories, Entries, Products, Tags, Users — captures all option labels.

### Complex fields

- **Address** — all enabled subfield labels and placeholders (Address Line 1/2/3, City, State, ZIP, Country)
- **Name** — Prefix, First, Middle, Last
- **Date** — on Formie 4, authored labels on enabled children in the active layout, including Day, Month, Year, Hour, Minute, Second, and AM/PM
- **Table** — column headings, each column's dropdown option labels, "Add Row" button text
- **Repeater** — the authored Add row label on Formie 4 and the Add/Remove labels on Formie 3
- **Agree** — description text, checked/unchecked values
- **Recipients** — recipient option display labels. Routing addresses, values, and tokens stay out of the catalog
- **Heading** — heading text content
- **Group** — all nested field translations (recursive)

## Smart deduplication

- If "First Name" appears in multiple forms or fields, it's stored only once.
- When text moves between forms, the context updates automatically.
- Translations marked "unused" are reactivated when the text is used again.

## Context format

Translation contexts follow these patterns:

| Type | Format |
|------|--------|
| Field labels | `formie.{formHandle}.{fieldHandle}.label` |
| Field options | `formie.{formHandle}.{fieldHandle}.option.{value}` |
| Subfield labels | `formie.{formHandle}.{fieldHandle}.{subfield}.label` |
| Table column headings | `formie.{formHandle}.{fieldHandle}.column.{index}` |
| Table column options | `formie.{formHandle}.{fieldHandle}.column.{index}.option.{value}` |
| Button text | `formie.{formHandle}.button.{type}` |
| Button text (multi-page forms) | `formie.{formHandle}.page.{index}.button.{type}` |

Forms with more than one page namespace their buttons by page, so a multi-page form's submit, back, and save buttons use the `page.{index}.button` form (the page index starts at `0`). Single-page forms keep the shorter `button.{type}` key. You only need these exact keys when hand-editing a CSV import — day-to-day capture fills them in for you.

## Capture and generate

This section is for re-capturing or generating files from the command line; the day-to-day flow above needs no commands.

If translations are missing, manually capture all Formie fields:

```bash title="PHP"
php craft translation-manager/translations/capture-provider formie
```

```bash title="DDEV"
ddev craft translation-manager/translations/capture-provider formie
```

You can also capture Formie strings from the Control Panel: open **Translation Manager → Maintenance → Capture**, pick Formie under **Provider to Capture**, and click **Capture Form Translations**. After capture, confirm the rows exist under category `formie`, have the target language, and are marked `translated` before testing the frontend.

Generate only Formie translation files:

```bash title="PHP"
php craft translation-manager/translations/generate-provider formie
```

```bash title="DDEV"
ddev craft translation-manager/translations/generate-provider formie
```

Generating files is required for `php-files` mode. Keep it in place for `hybrid` too, because database rows protect the live frontend runtime while `formie.php` supplies fallback values for missing database rows.

Saving or rescanning forms keeps an existing paragraph-based confirmation or error active while any included form uses it. New captures reuse an existing message key for each language.

## Testing checklist

1. Save the Formie form after adding or changing fields.
2. Confirm Translation Manager captured the expected rows in category `formie`.
3. Translate the rows for the target language and mark them translated.
4. If using `php-files`, generate Formie files and confirm `translations/{language}/formie.php` exists in the same runtime that serves frontend requests.
5. If using `hybrid`, keep generation enabled, then confirm database rows override PHP-file values and PHP-file values fill gaps when a database row is absent.
6. Load the frontend form in the target site language.

## Plugin name detection

Translation Manager detects Formie's configured plugin name (e.g. "Forms" instead of "Formie") and uses it throughout the interface. Configure it in `config/formie.php`:

```php
return [
    'pluginName' => 'Forms',
];
```
