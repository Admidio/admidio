# Hello World — the example Admidio plugin

Every convention in one place, so that each of them can be copied on its own. Copy this directory,
rename it, and you have a working plugin.

This is **not** the smallest useful plugin. That one is a `plugin.json` with its name and version,
plus the one thing it contributes: a `plugin.php` that registers a hook, a page `modules/index.php`
with its menu entry, or a `languages/` directory. Everything else here is shown because it has to be
shown somewhere, not because a plugin needs it.

```text
plugins/hello-world/
├── plugin.json                        the manifest — the only required file
├── plugin.php                         the entry file — included once when the plugin is loaded
├── modules/index.php                  the start page, an ordinary Admidio module file
├── src/Greeting.php                   a class, reached through the "autoload" mapping
├── src/ListActionExamples.php         the list_row_actions filter: add, hide, reorder, modify
├── languages/en.xml                   the language keys of the plugin
└── templates/plugin.hello-world.tpl   a Smarty template of the plugin
```

Only `plugin.json` is required. A plugin that just registers a hook needs `plugin.php` and nothing
else.

## The manifest

The directory name is the plugin ID and the only identity the plugin has. `name` and `description`
may be language keys, which is what this plugin uses. Everything else is optional:

* `version` — `X.Y.Z` for a stable release, or `X.Y.Z-(dev|alpha|beta|rc).N` for a prerelease, e.g.
  `"version": "2.0.0-beta.1"`. A prerelease is older than the release it leads up to, and the same
  string must be used in the plugin catalogue. Short numeric versions such as `"1"` and `"1.2"`
  are also accepted; missing components count as zero when choosing migration files.
* `id` — the plugin ID once more. If it is there, it has to equal the directory name, and the
  installer then accepts an archive whose folder is named differently — such as the source archive
  GitHub generates for a release tag (`admidio-hello-world-1.2.0/`). The folder is renamed to the ID
  when the plugin is installed.
* `requires` — version constraints for `admidio` and `php`, plus `extensions` and `plugins`. A
  constraint is a space separated list of terms that all have to match, e.g. `>=5.1 <6.0`; a term
  without an operator means `>=`.
* `autoload` — namespace prefix to directory. The prefix must not start with `Admidio\`, which
  belongs to the core, and the directory has to stay inside the plugin.
* `settings` — the preferences the plugin owns. They become ordinary Admidio preferences when the
  plugin is loaded, get a row in every organization when it is installed and are removed again when
  it is uninstalled. Each one declares a `type` (`string`, `boolean`, `integer`, `enum` or `array`),
  a `default`, and a `label` and `description` that may be language keys. That is enough for Admidio
  to build the settings form by itself, so a plugin only writes a preferences presenter when it
  wants more than the manifest can express.

  A setting **without** a `label` is not put into that form. A preference the plugin owns is not
  necessarily one this form edits — the position of an overview widget is edited in the overview
  preferences, and a plugin may keep state of its own that nobody is meant to type into.

  An `enum` lists its permitted values, and may instead name them so that the generated form has
  something readable to show:

  ```json
  "values": ["ASC", "DESC"]
  "values": {"first_name": "PLG_HELLO_WORLD_ADDRESS_FIRST_NAME", "full_name": "…"}
  ```

  An `integer` may bound what the generated form offers with `min`, `max` and `step`. The value is
  stored as an integer either way; a bound only restricts the input field.

  ```json
  "hello_world_repeat": { "type": "integer", "default": 3, "min": 0, "max": 20, "step": 1 }
  ```

* `preferences` — where the settings of the plugin appear in the Admidio preferences. `section`
  names one of the tabs and `sequence` places the panel inside it:

  ```json
  "preferences": { "section": "overview_extensions", "sequence": 20 }
  ```

  The tabs are `system`, `login_security`, `user_management`, `communication`, `content_management`,
  `overview_extensions` and `extensions`. A plugin is not restricted to the last two: a module that
  used to be part of the Admidio core keeps its own tab once it becomes a plugin. A plugin that
  names no section, or one that no longer exists, lands in `extensions`.

## The entry file

`plugin.php` is optional; a plugin needs it only if it has code to run on every request. It
registers what the plugin contributes and returns nothing. There is no plugin class, no
interface and no base class. It runs inside the fully initialized Admidio request, so it can call
any public Admidio API — normally it registers hooks:

```php
Hooks::addFilter('page_headline', array(Greeting::class, 'decorateHeadline'), 20, 2, 'hello-world');
```

## The action icons of the lists

Every row of an Admidio list ends with action icons - edit, delete, history, ... The
`list_row_actions` filter lets a plugin change them in **any** list. It receives the actions of one
row as an array, the ID of the list and the data of the row, and returns the actions that are shown:

```php
Hooks::addFilter('list_row_actions', array(ListActionExamples::class, 'adjustActions'), 20, 3, 'hello-world');
```

An action is an array with an `icon` and a `tooltip` and optionally an `id`, a `url`, a `popup` or a
`dataMessage` with a `dataHref`. An action with none of the targets is purely informational. Core
actions have stable IDs (`edit`, `delete`, `copy`, `history`, ...); name your own after the plugin,
e.g. `hello-world_greet`. `src/ListActionExamples.php` shows the four things a filter can do, each
as a separate branch:

* **add** an action to the contacts list that shows a message,
* **reorder** the contacts actions, so that the e-mail icon is the one that stays visible,
* **hide** the copy action of the announcements,
* **modify** the delete action of the menu entries, and add an informational icon to the row of this
  plugin in the plugin manager.

The first action of a row stays visible when the row has more than two actions, the others move
into the menu of the row. Hiding an action only removes its icon; the page behind it still checks
the permissions. The list IDs are the ones the core templates pass to `list.functions.tpl`.

The examples do nothing until the preference *Change the action icons of some lists* is switched on.

## The page

`modules/index.php` is a normal Admidio module file: `require_once` of `system/common.php`,
`admFuncVariableIsValid()`, `PagePresenter`, `FormPresenter`, services, `Entity`, `handleException()`.

It is always reachable at `plugins/hello-world/modules/index.php`. When the administrator switches on
the preference `plugin_module_pages`, Admidio additionally publishes it at
`modules/hello-world/index.php`. Never hardcode either form — ask `Plugin::getUrl('index.php')` which
one is live.

`modules/index.php` is the start page of the plugin: the menu entry Admidio creates when the plugin
is installed leads there. A plugin without it gets no menu entry, and so does one whose manifest
says `"menu": false`. Entries for other pages are created in `db_scripts/install.php`, with an
internal name that starts with the plugin ID and a hyphen (e.g. `hello-world-list`): Admidio links
them to the plugin, so they are shown only where it is enabled and are removed together with it.

Only the files directly below `modules/` are entry points. Everything else in the plugin — the entry
file, the classes below `src/` — is refused if it is requested directly.

## Database and lifecycle scripts

This plugin keeps no data of its own, so it has no `db_scripts/` directory. A plugin with tables puts
its scripts there:

```text
db_scripts/
├── install.sql        creates the newest schema when the plugin is installed
├── update_1_1.xml     the changes of version 1.1, and one file for every later minor version
├── update_1_2.xml
└── uninstall.sql      drops the tables when the plugin is removed
```

All of them are optional. The SQL files hold statements that each end with `;` at the end of a line,
and write `%PREFIX%` in front of every table name, e.g. `%PREFIX%_hello_world_greetings`.

**Installing.** A new installation runs `install.sql`, which creates the schema as the installed
version needs it — as `db.sql` does for Admidio itself. The update scripts do **not** run: Admidio
records the last step of the installed version's update file, so that a later update starts after it.
`install.sql` therefore has to be kept up to date with every update script.

**Updating.** When the version in `plugin.json` is raised, Admidio runs the update scripts from the
installed version up to the new one, each step once. A patch release may add steps to the update file
of its minor version; only the new ones run. A step is an SQL statement or a static method of the
class `UpdateStepsCode` in the namespace `Service\` below the first prefix of `autoload`:

```xml
<?xml version="1.0" encoding="UTF-8"?>
<update>
    <step id="10">ALTER TABLE %PREFIX%_hello_world_greetings ADD COLUMN hwg_language varchar(10)</step>
    <step id="20" database="pgsql">CREATE INDEX %PREFIX%_idx_hwg_language ON %PREFIX%_hello_world_greetings (hwg_language)</step>
    <step id="30">UpdateStepsCode::updateStep30FillTheLanguage</step>
    <step>stop</step>
</update>
```

`database="mysql"` or `database="pgsql"` limits a step to one database, `error="ignore"` keeps a
failing SQL statement from stopping the update. A failing step stops the update; the plugin then waits
for its update, and the next attempt resumes at that step.

**Taking over an earlier version.** A plugin may replace one from before the plugin system: a folder
without a `plugin.json`, with its settings in a `config.php`, maybe with tables of its own and with a
menu entry it inserted itself. Then the update scripts run from the first one on, after `install.sql`,
and convert what the old version left behind; `LegacyConfig::import()` takes the settings of the old
`config.php` over. Because `install.sql` has run before them, these steps meet a database that may
already be in the newest shape, so a step that changes a table is written with `error="ignore"`.
Admidio treats an installation as such a takeover when

* the plugin manager, the plugin directory or `plugin:install --replace` replaced a folder without a
  `plugin.json` — Admidio remembers that until the plugin is installed, even in a later request,
* the update of Admidio to 6.0 converts one of its own plugins,
* the folder of the earlier version is still in `adm_plugins/`, because the update to 6.0 could not
  move it, or
* `UpdateStepsCode::isTakeOver()` of the plugin returns `true`. That is for an earlier version whose
  folder is gone or had another name, but whose tables are still there. The method is optional and
  static, and it runs before `install.sql`, so it sees the database as the earlier version left it:

  ```php
  public static function isTakeOver(): bool
  {
      global $gDb;

      return $gDb->tableExists(TABLE_PREFIX . '_hello_world_greetings');
  }
  ```

A `config.php` beside the `plugin.json` is an ordinary file of the plugin and is never taken over.
An administrator who copies the files of the new version over the old folder by hand therefore
renames the old `config.php` to `config.legacy.php` first; Admidio then takes the earlier version and
its settings over as if the plugin manager had replaced the folder. Installing the new version
through the plugin manager or `plugin:install --replace` does that by itself.

**Removing.** Removing a plugin takes it away from every organization and destroys its data:
`uninstall.sql` runs, and the preferences, the menu entry and the files of the plugin are removed
with it. That needs the files of the plugin: a plugin whose folder is already gone is removed without
`uninstall.sql`, so its tables stay and have to be dropped by hand. An administrator who only wants
to stop using a plugin disables it instead, which keeps everything.

## Trying it out

1. Install the plugin in *Administration → Extensions*.
2. Open its page.
3. Switch on *Show the greeting in every headline* to see the hook change what the core produces.
4. Switch on *Change the action icons of some lists* and look at the contacts, announcements, menu
   and plugin lists.
5. Disable the plugin and open its page again: it is refused.
