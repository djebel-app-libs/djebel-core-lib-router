<?php
/*
dj_lib_id: djebel-core-lib-router
dj_lib_name: Djebel Core Router
dj_version: 1.0.0
dj_description: Maps a request path against static and {param} route patterns — a plugin declares routes instead of hand-parsing segments. Extraction only: the consumer validates every param.
dj_min_php_ver: 5.6
*/

// Not a plugin: it registers nothing and is called, never triggered. Deps:
// Dj_App_String_Util, Dj_App_Result, Dj_App_Exception (base of this lib's exception) and
// Dj_App_Hooks, which only dispatch() reaches; Dj_App_Request is touched ONLY when match()
// is called with no path — the smart default resolves the current request's path lazily,
// so headless unit tests that pass explicit paths never need a web request.
// A pre-defined / custom implementation wins: if the class already exists, don't redeclare.
if (class_exists('Dj_App_Core_Lib_Router')) {
    return;
}

class Dj_App_Core_Lib_Router
{
    // The route table dispatch() is about to match against: [pattern => route id].
    const FILTER_ROUTES = 'app.core.router.routes';

    // The Dj_App_Result dispatch() arrived at, whether or not anything matched.
    const FILTER_MATCH = 'app.core.router.match';

    // All-literal (static) patterns, keyed by normalized pattern — resolved with ONE
    // exact-match lookup. A static pattern is the maximum specificity for its length,
    // so checking it first can never shadow a more specific route.
    private $static_routes = [];

    // Param-bearing routes bucketed by segment count and, inside each bucket, keyed
    // by normalized pattern (so re-adding replaces) and kept sorted MOST SPECIFIC
    // FIRST. match() then rejects wrong-length paths with one isset() and takes the
    // first hit — no per-request specificity compares.
    private $routes_by_count = [];

    /**
     * Registers one route pattern. A `{param}` placeholder spans a WHOLE segment
     * (name: word chars + hyphen, e.g. `{app-version}`); everything else is a
     * literal segment matched exactly.
     *   $router_obj->add('/releases/{channel}', 'releases');
     * An invalid definition is a programming error — it THROWS (nothing registers):
     * empty/non-scalar args, an empty segment ('//'), a malformed placeholder, or
     * a duplicate {param} name.
     * @param string $pattern e.g. '/{name}/latest/{os}/{channel}'
     * @param string $route Consumer's route id, handed back by match().
     * @return bool true — invalid definitions throw instead of half-registering.
     * @throws Dj_App_Core_Lib_Router_Exception
     */
    public function add($pattern, $route)
    {
        if (empty($pattern) || !is_scalar($pattern)) {
            throw new Dj_App_Core_Lib_Router_Exception('Empty or non-scalar route pattern', [
                'pattern' => $pattern,
            ]);
        }

        if (empty($route) || !is_scalar($route)) {
            throw new Dj_App_Core_Lib_Router_Exception('Empty or non-scalar route id', [
                'pattern' => $pattern,
                'route' => $route,
            ]);
        }

        // Leading/trailing slashes never distinguish routes — '/releases/stable/' and
        // 'releases/stable' normalize to the same key.
        $pattern = Dj_App_String_Util::trim($pattern, '/');

        $segments = $pattern == '' ? [] : explode('/', $pattern);
        $segment_count = count($segments);
        $parsed_segments = [];
        $seen_params = [];
        $literal_count = 0;
        $literal_bitmask = 0;

        foreach ($segments as $idx => $segment) {
            // An empty segment ('//') defines a route no request path can reach —
            // reject the dead route.
            if ($segment == '') {
                throw new Dj_App_Core_Lib_Router_Exception('Route pattern contains an empty segment', [
                    'pattern' => $pattern,
                ]);
            }

            // First-char gate skips the regex for literal segments (the common case).
            // A leading '{' signals placeholder INTENT — a name that doesn't parse is
            // a typo, never a literal.
            if ($segment[0] == '{') {
                // `{name}` spanning the whole segment; name = word chars + hyphen.
                if (!preg_match('/^\{([\w\-]+)\}$/', $segment, $matches)) {
                    throw new Dj_App_Core_Lib_Router_Exception('Malformed {param} placeholder in route pattern', [
                        'pattern' => $pattern,
                        'segment' => $segment,
                    ]);
                }

                $param_name = $matches[1];

                // A duplicate name would collapse both segments into ONE extracted
                // param (last wins) — a misleading definition.
                if (isset($seen_params[$param_name])) {
                    throw new Dj_App_Core_Lib_Router_Exception('Duplicate {param} name in route pattern', [
                        'pattern' => $pattern,
                        'param' => $param_name,
                    ]);
                }

                $seen_params[$param_name] = 1;
                $parsed_segments[] = [ 'param' => $param_name, ];
                continue;
            }

            $parsed_segments[] = [ 'literal' => $segment, ];
            $literal_count++;

            // Earlier segment = higher bit, so a leftmost literal outranks.
            $literal_bitmask |= 1 << ($segment_count - 1 - $idx);
        }

        // All literals -> static: one exact-match lookup at match() time, and it
        // never enters the walked buckets.
        if ($literal_count == $segment_count) {
            $this->static_routes[$pattern] = [
                'route' => $route,
                'pattern' => $pattern,
            ];

            return true;
        }

        // One sortable int: literal COUNT above the bitmask range, POSITION below —
        // more literals first, then the earlier-placed literal.
        $score = ($literal_count << $segment_count) | $literal_bitmask;

        $this->routes_by_count[$segment_count][$pattern] = [
            'route' => $route,
            'pattern' => $pattern,
            'segments' => $parsed_segments,
            'score' => $score,
        ];

        // Buckets are tiny (a handful of routes) — sorting at add() time keeps
        // every match() compare-free.
        uasort($this->routes_by_count[$segment_count], [$this, 'compareRouteDefs']);

        return true;
    }

    /**
     * Matches a request path against the registered patterns. The most SPECIFIC
     * matching route wins — insertion order never decides. A trailing slash hits
     * the same route. Params are extracted, never validated — that is the consumer's
     * job. No match answers an error Result (a 404, not an exceptional condition).
     * @param string|null $web_path e.g. '/api/releases/stable'; null (default) = the current request's path.
     * @return Dj_App_Result route, pattern, params on success
     */
    public function match($web_path = null)
    {
        $res_obj = new Dj_App_Result();

        // NOTE: is_null, not empty() — '' and '/' are real root paths a caller may
        // pass explicitly; only an OMITTED arg falls back to the current request.
        if (is_null($web_path)) {
            $req_obj = Dj_App_Request::getInstance();
            $web_path = $req_obj->getRelWebPath();
        }

        if (!is_scalar($web_path)) {
            return $res_obj;
        }

        $web_path = Dj_App_String_Util::trim($web_path, '/');

        // Static patterns first: one exact-match lookup, no walking.
        if (isset($this->static_routes[$web_path])) {
            $route_def = $this->static_routes[$web_path];

            $res_obj->route = $route_def['route'];
            $res_obj->pattern = $route_def['pattern'];
            $res_obj->params = [];
            $res_obj->status(true);

            return $res_obj;
        }

        if (empty($this->routes_by_count)) {
            return $res_obj;
        }

        $path_segments = $web_path == '' ? [] : explode('/', $web_path);
        $path_segment_count = count($path_segments);

        // Only routes with this exact segment count can match — one lookup
        // rejects every other length.
        if (!isset($this->routes_by_count[$path_segment_count])) {
            return $res_obj;
        }

        // No route can match a path with an empty segment ('//'): literals are
        // never empty and a {param} spans exactly one NON-empty segment. One scan
        // here keeps the per-route walk compare-only.
        if (in_array('', $path_segments)) {
            return $res_obj;
        }

        // Sorted most-specific-first, so the FIRST hit IS the winner.
        foreach ($this->routes_by_count[$path_segment_count] as $route_def) {
            $params = [];
            $is_match = true;

            foreach ($route_def['segments'] as $idx => $segment) {
                $value = $path_segments[$idx];

                if (isset($segment['literal'])) {
                    // Strict compare: literal '0' must not match segment '00'
                    // (loose == folds numeric strings).
                    if ($segment['literal'] !== $value) {
                        $is_match = false;
                        break;
                    }
                } else {
                    $params[$segment['param']] = $value;
                }
            }

            if (!$is_match) {
                continue;
            }

            $res_obj->route = $route_def['route'];
            $res_obj->pattern = $route_def['pattern'];
            $res_obj->params = $params;
            $res_obj->status(true);

            return $res_obj;
        }

        return $res_obj;
    }

    /**
     * Collects the routes, matches a path against them and runs the one that won. A filter
     * runs on each side of the match, so both the table and the decision are open.
     *
     *   $res_obj = $router_obj->dispatch([ 'routes' => [ '/dl/{name}' => [$obj, 'serve'], ], ]);
     *
     * A route's key is its pattern and its value is what handles it, called with the
     * matched params. A handler answering with a Dj_App_Result IS the answer; anything
     * else rides back on the match under `output`, so one that renders or returns nothing
     * still leaves a usable Result behind.
     *
     * add() and match() remain the direct way in, for a caller that wants the decision
     * without the running.
     * @param array $inp_params routes ([pattern => callable]), web_path (omitted or null =
     *        the current request's path, as match())
     * @return Dj_App_Result the handler's, or the match — an error Result when nothing matched
     * @throws Dj_App_Core_Lib_Router_Exception when a route is given something uncallable
     */
    public function dispatch($inp_params = [])
    {
        $routes = empty($inp_params['routes']) ? [] : $inp_params['routes'];

        // isset, not empty: '' and '/' are real root paths a caller may pass, and only an
        // absent web_path means "whatever this request is".
        $web_path = isset($inp_params['web_path']) ? $inp_params['web_path'] : null;

        $ctx = [ 'web_path' => $web_path, ];

        // The table as it stands before any of it is matched.
        $routes = Dj_App_Hooks::applyFilter(self::FILTER_ROUTES, $routes, $ctx);

        // The pattern IS the id: it is unique by construction, so nothing has to invent a
        // second name for the same route or keep the two in step.
        foreach ($routes as $pattern => $handler) {
            // Checked as routes are taken in, not when one is run: a route that cannot
            // work is then refused while it is being declared, rather than on the request
            // that first needed it. A closure does not pass, so no route ends up held by
            // something that cannot be named again to remove it.
            $check_ctx = [
                'hook_name' => $pattern,
                'callback' => $handler,
            ];

            $check_res_obj = Dj_App_Hooks::checkAllowed($check_ctx);

            if ($check_res_obj->isError()) {
                throw new Dj_App_Core_Lib_Router_Exception($check_res_obj->msg(), [
                    'pattern' => $pattern,
                ]);
            }

            $this->add($pattern, $pattern);
        }

        $res_obj = $this->match($web_path);

        // The decision once it is made — a hit, or the error Result for a path that
        // matched nothing.
        $ctx['routes'] = $routes;
        $res_obj = Dj_App_Hooks::applyFilter(self::FILTER_MATCH, $res_obj, $ctx);

        if ($res_obj->isError()) {
            return $res_obj;
        }

        $route = $res_obj->route;

        // Every registered route has a handler, so a winner without one came from the
        // filter above — a listener claiming a path it means to answer itself. Its Result
        // is the answer and there is nothing here to run.
        if (empty($routes[$route])) {
            return $res_obj;
        }

        // Called straight off the variable: nothing is allocated to make the call, and
        // every callable shape already works this way.
        $handler = $routes[$route];
        $handler_res = $handler($res_obj->params);

        if ($handler_res instanceof Dj_App_Result) {
            return $handler_res;
        }

        $res_obj->output = $handler_res;

        return $res_obj;
    }

    /**
     * uasort callback: higher specificity score first; identical shapes fall back to
     * the pattern string — fully deterministic, so registration order never decides.
     * @param array $route_def
     * @param array $other_route_def
     * @return int
     */
    public function compareRouteDefs($route_def, $other_route_def)
    {
        if ($route_def['score'] != $other_route_def['score']) {
            $score_delta = $other_route_def['score'] - $route_def['score'];

            return $score_delta;
        }

        $pattern_cmp = strcmp($route_def['pattern'], $other_route_def['pattern']);

        return $pattern_cmp;
    }

    /**
     * Drops every registered route — lets tests start clean (no reflection hacks).
     * @return bool
     */
    public function clear()
    {
        $this->static_routes = [];
        $this->routes_by_count = [];

        return true;
    }

    public static function getInstance()
    {
        static $instance = null;

        if (is_null($instance)) {
            $instance = new static();
        }

        return $instance;
    }
}

class Dj_App_Core_Lib_Router_Exception extends Dj_App_Exception {}
