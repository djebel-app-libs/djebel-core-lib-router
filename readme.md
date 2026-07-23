# djebel-core-lib-router

Maps a request path against `{param}` route patterns, so a plugin declares its routes
instead of hand-parsing segments. **Extraction only** — the router never validates a
param's value; the consumer does.

Class: `Dj_App_Core_Lib_Router` · lib id: `djebel-core-lib-router` · min PHP: 5.6

Dependencies: `Dj_App_String_Util` (the project-standard trim) and `Dj_App_Result` —
the unit tests load those two files plus `lib.php`, no web request and no bootstrap.

## Install

Add as a submodule under the app's private lib dir:

```bash
git submodule add git@github.com:djebel-app-libs/djebel-core-lib-router.git \
    .ht_djebel/app/lib/djebel-core-lib-router
```

Then enable lib loading in `.ht_djebel/conf/app.ini`:

```ini
[app]
load_libs = 1
```

## Usage

```php
Dj_App_Lib::loadLib('djebel-core-lib-router');
$router_obj = Dj_App_Core_Lib_Router::getInstance();

$router_obj->add('/api/releases/{channel}', 'releases');
$router_obj->add('/dl/{name}/latest/{os}/{channel}', 'resolve');
$router_obj->add('/dl/{version}/{file}', 'download');

$match_res = $router_obj->match($web_path);

if ($match_res->isError()) {
    return; // not ours — a 404, not an exceptional condition
}

// $match_res->route = 'releases', ->pattern = 'api/releases/{channel}',
// ->params = [ 'channel' => 'stable', ]
```

## API

### `add($pattern, $route)`

Registers one pattern. A `{param}` placeholder spans a WHOLE segment; everything else
is a literal segment matched exactly. Re-adding a pattern replaces it. Leading/trailing
slashes never distinguish routes.

### `match($web_path)`

Takes a plain string (unit-testable without a web request). Answers a `Dj_App_Result` —
`route`, `pattern`, `params` on success; an **error Result** (`isError()`) when nothing
matches.

Rules:

- The most SPECIFIC matching route wins: more literal segments first, then the
  earlier-placed literal, then the pattern string. **Insertion order never decides.**
- A trailing slash hits the same route.
- A param matches exactly one non-empty segment — it never spans a `/`.
- Params are extracted, never validated.

### `clear()`

Drops every registered route (test isolation).

## Tests

`tests/bootstrap.php` locates djebel-app and reuses the CORE's own test bootstrap
(headless — every core lib loads, nothing serves), then loads this lib. Test files
hand-list nothing.

```bash
./vendor/bin/phpunit --bootstrap tests/bootstrap.php tests/RouterTest.php
```

## Overriding

The class is declared behind a `class_exists()` guard, so an app that defines its own
`Dj_App_Core_Lib_Router` before the lib loads keeps its version.

## License

GPL-2.0
