# local_moopsext — Moodle Operations Extensions

Custom Moodle local plugin that exposes high-level course-management operations as external functions. All functions are callable through the `webservice_mcp` plugin, making them directly usable as MCP tools from Claude Code or any JSON-RPC 2.0 client.

## Functions

| External function | Capability required | Description |
|---|---|---|
| `local_moopsext_clone_course` | `moodle/course:create`, `moodle/backup:backupcourse`, `moodle/restore:restorecourse` | Backup + restore + metadata update. Excludes users, grades, logs, comments, badges. |
| `local_moopsext_list_activities` | `moodle/course:view` | List quizzes, assignments, lessons, feedback, and choice activities with their open/close dates |
| `local_moopsext_shift_dates` | `moodle/course:update` | Shift all activity dates by ±N days; also updates calendar events and optionally course start/end |
| `local_moopsext_set_timeline` | `moodle/course:update` | Distribute activities across weekly slots (modes: `section`, `order`, `map`) |
| `local_moopsext_import_quiz_xml` | `moodle/question:add`, `mod/quiz:addinstance` | Import Moodle question XML into a course question bank and optionally auto-create a quiz |
| `local_moopsext_enroll_users` | `enrol/manual:enrol` | Bulk enrol by email / username / id with missing-user reporting |
| `local_moopsext_generate_groups` | `moodle/course:managegroups` | Auto-create N groups and distribute enrolled students (random or alphabetical) |
| `local_moopsext_broadcast_announcement` | `mod/forum:addnews` | Post an announcement to the news forum of one or many courses |

## Install

```bash
# From the repo root
./scripts/deploy_moopsext.sh
```

This script:
1. SCPs `local/moopsext/` to `/tmp/moopsext/` on `ftds_moodle`
2. Moves it into `/var/www/html/moodle/local/moopsext/` with `www-data:www-data` ownership
3. Runs `admin/cli/upgrade.php --non-interactive` (registers new external functions in the DB)
4. Calls each function's registration helper to add it to the `mcp_service` (id=3)
5. Runs a smoke test (`list_activities` on course 8) to verify the MCP pipeline is live

## Adding a new function

1. Create a class at `classes/external/<name>.php`:
   ```php
   namespace local_moopsext\external;
   use core_external\external_api;
   use core_external\external_function_parameters;
   use core_external\external_single_structure;
   use core_external\external_value;

   class my_new_function extends external_api {
       public static function execute_parameters(): external_function_parameters { ... }
       public static function execute_returns(): external_single_structure { ... }
       public static function execute(...): array { ... }
   }
   ```

2. Register it in `db/services.php` (inside the `$functions` array):
   ```php
   'local_moopsext_my_new_function' => [
       'classname'    => \local_moopsext\external\my_new_function::class,
       'methodname'   => 'execute',
       'description'  => 'What it does',
       'type'         => 'read' | 'write',
       'capabilities' => 'moodle/course:view',
       'ajax'         => true,
       'services'     => [],
   ],
   ```

3. Bump `version.php` (last digit of `$plugin->version`).

4. Add the function name to the list in `../../scripts/deploy_moopsext.sh` (the `$functions` array in the PHP one-liner).

5. Run `./scripts/deploy_moopsext.sh` from the repo root. The new function will be live and callable as `mcp__moodle__local_moopsext_my_new_function` from Claude Code.

## Directory layout

```
local/moopsext/
├── version.php
├── db/
│   ├── access.php           # Capability definition: local/moopsext:use
│   └── services.php         # External function registry
├── classes/external/
│   ├── clone_course.php
│   ├── list_activities.php
│   ├── shift_dates.php
│   ├── set_timeline.php
│   ├── import_quiz_xml.php
│   ├── enroll_users.php
│   ├── generate_groups.php
│   └── broadcast_announcement.php
└── lang/en/local_moopsext.php
```
