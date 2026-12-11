# Requirements

## System Requirements

| Requirement | Version |
|-------------|---------|
| [Craft CMS](https://craftcms.com/) | 5.12.6+ |
| [PHP](https://php.net/) | 8.2+ |

## Dependencies

Composer pulls these packages automatically. Craft plugin dependencies also need to be installed in the Control Panel.

| Package | Version | Purpose |
|---------|---------|---------|
| [lindemannrock/craft-plugin-base](https://github.com/LindemannRock/craft-plugin-base) | 5.41.1+ | Shared base plugin utilities (helpers, traits, layouts) |
| [lindemannrock/craft-logging-library](https://github.com/LindemannRock/craft-logging-library) | 5.21.2+ | Required by Composer; install in CP for log viewing |

## Optional Form Integrations

Translation Manager can capture provider strings when these form plugins are installed and enabled.

| Provider | Supported versions on Craft 5 | Notes |
|----------|--------------------------|-------|
| [Formie](https://verbb.io/craft-plugins/formie/features) | 3.x from 3.1.14, or 4.x from 4.2.0 | Captures Formie form, page, field, option, and button text. |
| [Freeform](https://plugins.craftcms.com/freeform) | 5.x from 5.15.6.1 | Works with any Freeform edition supported by that version. |
