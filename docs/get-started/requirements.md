# Requirements

## System Requirements

| Requirement | Version |
|-------------|---------|
| [Craft CMS](https://craftcms.com/) | 5.12.7+ |
| [PHP](https://php.net/) | 8.2+ |

## Dependencies

Composer pulls these packages automatically. Craft plugin dependencies also need to be installed in the Control Panel.

| Package | Version | Purpose |
|---------|---------|---------|
| [lindemannrock/craft-plugin-base](https://github.com/LindemannRock/craft-plugin-base) | 5.44.0+ | Shared base plugin utilities (helpers, traits, layouts) |
| [lindemannrock/craft-logging-library](https://github.com/LindemannRock/craft-logging-library) | 5.21.4+ | Required by Composer; install in CP for log viewing |

## Optional Form Integrations

Translation Manager can capture provider strings when these form plugins are installed and enabled.

| Provider | Supported versions on Craft 5 | Notes |
|----------|--------------------------|-------|
| [Formie](https://verbb.io/craft-plugins/formie/features) | 3.x from 3.1.14, or 4.x from 4.7.0 | Captures Formie form, page, field, option, and button text. |
| [Freeform](https://plugins.craftcms.com/freeform) | 5.x from 5.15.6.1 | Works with any Freeform edition supported by that version. |

## Upgrading to Formie 4.7.0

If you previously disabled a field type, preview existing forms before going live. Formie now keeps saved fields of that type on the form, so inputs that were hidden may reappear. Disabling the type prevents editors from adding new fields of that type. Remove any unwanted fields from the form itself. Check the translated labels on each affected form.
