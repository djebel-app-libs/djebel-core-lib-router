<?php
/**
 * Unit tests for Dj_App_Core_Lib_Router::match(). Run via the lib's test
 * bootstrap (see the readme) — the CORE loads every core lib itself; nothing is
 * hand-listed here.
 */

use PHPUnit\Framework\TestCase;

class Dj_App_Core_Lib_Router_Test extends TestCase
{
    private $router_obj;

    protected function setUp(): void
    {
        $this->router_obj = Dj_App_Core_Lib_Router::getInstance();
    }

    protected function tearDown(): void
    {
        $this->router_obj->clear();
    }

    public function addDlRoutes()
    {
        $this->router_obj->add('/api/releases/{channel}', 'releases');
        $this->router_obj->add('/dl/{name}/latest/{os}/{channel}', 'resolve');
        $this->router_obj->add('/dl/{name}/{version}/{os}/{channel}', 'resolve');
        $this->router_obj->add('/dl/{version}/{file}', 'download');
    }

    public function testTrailingLiteralActionForm()
    {
        // A trailing literal after params makes an action-style route distinguishable
        // from the plain form of the same length prefix.
        $this->router_obj->add('/dl/{version}/{file}', 'download');
        $this->router_obj->add('/dl/{version}/{file}/download', 'download_action');
        $match_res = $this->router_obj->match('/dl/1.2.0/report.pdf/download');

        $this->assertTrue($match_res->isSuccess());
        $this->assertSame('download_action', $match_res->route);

        $expected_params = [
            'version' => '1.2.0',
            'file' => 'report.pdf',
        ];

        $this->assertSame($expected_params, $match_res->params);
    }

    public function testLiteralRouteWithOneParam()
    {
        $this->addDlRoutes();
        $match_res = $this->router_obj->match('/api/releases/stable');

        $this->assertTrue($match_res->isSuccess());
        $this->assertSame('releases', $match_res->route);
        $this->assertSame([ 'channel' => 'stable', ], $match_res->params);
    }

    public function testTrailingSlashHitsTheSameRoute()
    {
        $this->addDlRoutes();
        $match_res = $this->router_obj->match('/api/releases/stable/');

        $this->assertTrue($match_res->isSuccess());
        $this->assertSame('releases', $match_res->route);
        $this->assertSame([ 'channel' => 'stable', ], $match_res->params);
    }

    public function testLatestResolverFormExtractsEveryParam()
    {
        $this->addDlRoutes();
        $match_res = $this->router_obj->match('/dl/oterm/latest/windows/stable');

        $this->assertTrue($match_res->isSuccess());
        $this->assertSame('resolve', $match_res->route);

        // The mid-pattern literal 'latest' wins over the pinned form,
        // so no 'version' param is extracted.
        $this->assertSame('dl/{name}/latest/{os}/{channel}', $match_res->pattern);
        $this->assertArrayNotHasKey('version', $match_res->params);

        $expected_params = [
            'name' => 'oterm',
            'os' => 'windows',
            'channel' => 'stable',
        ];

        $this->assertSame($expected_params, $match_res->params);
    }

    public function testVersionPinnedResolverForm()
    {
        $this->addDlRoutes();
        $match_res = $this->router_obj->match('/dl/oterm/1.0.0/windows/stable');

        $this->assertTrue($match_res->isSuccess());
        $this->assertSame('resolve', $match_res->route);
        $this->assertSame('dl/{name}/{version}/{os}/{channel}', $match_res->pattern);

        $expected_params = [
            'name' => 'oterm',
            'version' => '1.0.0',
            'os' => 'windows',
            'channel' => 'stable',
        ];

        $this->assertSame($expected_params, $match_res->params);
    }

    public function testVersionedArtifactRoute()
    {
        $this->addDlRoutes();
        $match_res = $this->router_obj->match('/dl/1.2.0/oterm-1.2.0-windows-x64.zip');

        $this->assertTrue($match_res->isSuccess());
        $this->assertSame('download', $match_res->route);

        $expected_params = [
            'version' => '1.2.0',
            'file' => 'oterm-1.2.0-windows-x64.zip',
        ];

        $this->assertSame($expected_params, $match_res->params);
    }

    public function testMostSpecificWinsRegardlessOfInsertionOrder()
    {
        // '/releases/stable' fits BOTH '/{version}/{file}' and '/releases/{channel}'.
        // The literal pattern must win with either registration order.
        $this->router_obj->add('/{version}/{file}', 'download');
        $this->router_obj->add('/releases/{channel}', 'releases');
        $match_res = $this->router_obj->match('/releases/stable');

        $this->assertSame('releases', $match_res->route);

        $this->router_obj->clear();

        $this->router_obj->add('/releases/{channel}', 'releases');
        $this->router_obj->add('/{version}/{file}', 'download');
        $match_res = $this->router_obj->match('/releases/stable');

        $this->assertSame('releases', $match_res->route);
    }

    public function testEarlierLiteralBreaksAnEqualLiteralCountTie()
    {
        $this->router_obj->add('/{version}/list', 'versions');
        $this->router_obj->add('/releases/{channel}', 'releases');
        $match_res = $this->router_obj->match('/releases/list');

        // Both have 1 literal + 1 param; the leftmost literal is more specific.
        $this->assertSame('releases', $match_res->route);
    }

    public function testNoMatchIsAnErrorResult()
    {
        $this->addDlRoutes();
        $match_res = $this->router_obj->match('/nope/at/all/here/really');

        $this->assertInstanceOf(Dj_App_Result::class, $match_res);
        $this->assertTrue($match_res->isError());
    }

    public function testSegmentCountMustMatchExactly()
    {
        $this->addDlRoutes();

        // A param never spans a slash — 6 segments fit no registered pattern.
        $match_res = $this->router_obj->match('/dl/oterm/1.2.0/windows/stable/extra');

        $this->assertTrue($match_res->isError());
    }

    public function testEmptySegmentNeverMatchesAParam()
    {
        $this->addDlRoutes();
        $match_res = $this->router_obj->match('/dl/oterm//windows/stable');

        $this->assertTrue($match_res->isError());
    }

    public function testStaticRouteWinsOverParamRouteOfSameShape()
    {
        $this->router_obj->add('/releases/{channel}', 'releases');
        $this->router_obj->add('/releases/latest', 'releases_latest');

        // The all-literal pattern takes its exact path...
        $match_res = $this->router_obj->match('/releases/latest');

        $this->assertSame('releases_latest', $match_res->route);
        $this->assertEmpty($match_res->params);

        // ...and the param route still takes everything else.
        $match_res = $this->router_obj->match('/releases/stable');

        $this->assertSame('releases', $match_res->route);
    }

    public function testRootPatternMatchesRootPath()
    {
        $this->router_obj->add('/', 'home');
        $match_res = $this->router_obj->match('/');

        $this->assertTrue($match_res->isSuccess());
        $this->assertSame('home', $match_res->route);
        $this->assertEmpty($match_res->params);
    }

    public function testEmptyRouteTableMatchesNothing()
    {
        $match_res = $this->router_obj->match('/api/releases/stable');

        $this->assertTrue($match_res->isError());
    }

    public function testAddThrowsOnEmptySegmentInPattern()
    {
        // A '//' pattern defines a route no request path can reach.
        $this->expectException(Dj_App_Core_Lib_Router_Exception::class);
        $this->router_obj->add('/a//b', 'dead_literal');
    }

    public function testAddThrowsOnDuplicateParamNames()
    {
        // Params would collapse to the LAST segment's value — misleading definition.
        $this->expectException(Dj_App_Core_Lib_Router_Exception::class);
        $this->router_obj->add('/dl/{version}/{version}', 'dupe');
    }

    public function testAddThrowsOnMalformedPlaceholder()
    {
        // A leading '{' signals placeholder intent — a name that doesn't parse is
        // a typo, never a literal.
        $this->expectException(Dj_App_Core_Lib_Router_Exception::class);
        $this->router_obj->add('/api/{app version}/info', 'info');
    }

    public function testHyphenatedParamNameMatches()
    {
        $this->router_obj->add('/api/{app-version}/info', 'info');
        $match_res = $this->router_obj->match('/api/1.2.0/info');

        $this->assertTrue($match_res->isSuccess());
        $this->assertSame([ 'app-version' => '1.2.0', ], $match_res->params);
    }

    public function testMatchDefaultsToCurrentRequestPath()
    {
        // Headless test env: the current request path resolves to '/'.
        $this->router_obj->add('/', 'home');
        $match_res = $this->router_obj->match();

        $this->assertTrue($match_res->isSuccess());
        $this->assertSame('home', $match_res->route);
    }

    public function testAddThrowsOnNonScalarRoute()
    {
        $bad_route = [ 'not', 'scalar', ];

        $this->expectException(Dj_App_Core_Lib_Router_Exception::class);
        $this->router_obj->add('/api/releases/{channel}', $bad_route);
    }

    public function testDispatchMatchesAndRunsTheHandlerWithItsParams()
    {
        $dispatch_params = [
            'routes' => [ '/dl/{name}/latest' => ['Dj_App_Core_Lib_Router_Test', 'handleWithResult'], ],
            'web_path' => '/dl/oterm/latest',
        ];

        $res_obj = $this->router_obj->dispatch($dispatch_params);

        $this->assertTrue($res_obj->isSuccess());
        $this->assertSame('oterm', $res_obj->handled_name, 'the handler ran and saw the matched params');
    }

    /**
     * A handler that renders or answers with something that is not a Result still leaves a
     * usable match behind, so one contract serves both kinds.
     */
    public function testDispatchCarriesBackWhatANonResultHandlerAnswered()
    {
        $dispatch_params = [
            'routes' => [ '/dl/{name}' => ['Dj_App_Core_Lib_Router_Test', 'handleWithString'], ],
            'web_path' => '/dl/oterm',
        ];

        $res_obj = $this->router_obj->dispatch($dispatch_params);

        $this->assertTrue($res_obj->isSuccess());
        $this->assertSame('/dl/{name}', $res_obj->route);
        $this->assertSame('served oterm', $res_obj->output);
    }

    /**
     * A route that matched but cannot be run is a wiring mistake, not a 404.
     */
    public function testDispatchRefusesARouteWhoseHandlerCannotBeCalled()
    {
        $dispatch_params = [
            'routes' => [ '/dl/{name}' => 'not_a_callable', ],
            'web_path' => '/dl/oterm',
        ];

        $this->expectException(Dj_App_Core_Lib_Router_Exception::class);
        $this->router_obj->dispatch($dispatch_params);
    }

    /**
     * Handlers are held to the rules a hook callback is, so the one shape that cannot be
     * unregistered later never becomes a route in the first place.
     */
    public function testDispatchRefusesAClosureHandler()
    {
        $closure_handler = function ($params) {
            return $params;
        };

        $dispatch_params = [
            'routes' => [ '/dl/{name}' => $closure_handler, ],
            'web_path' => '/dl/oterm',
        ];

        $this->expectException(Dj_App_Core_Lib_Router_Exception::class);
        $this->router_obj->dispatch($dispatch_params);
    }

    /**
     * A path nothing claims is a 404, not an exceptional condition, so it comes back as an
     * error Result exactly as match() would give it.
     */
    public function testDispatchAnswersAnErrorWhenNothingMatches()
    {
        $dispatch_params = [
            'routes' => [ '/dl/{name}' => ['Dj_App_Core_Lib_Router_Test', 'handleWithString'], ],
            'web_path' => '/nothing/here/at/all',
        ];

        $match_res = $this->router_obj->dispatch($dispatch_params);

        $this->assertTrue($match_res->isError());
    }

    /**
     * The table is open before it is matched, so a route that was never in the caller's
     * own list can still win.
     */
    public function testDispatchLetsTheRoutesFilterAddARoute()
    {
        Dj_App_Hooks::addFilter(Dj_App_Core_Lib_Router::FILTER_ROUTES, ['Dj_App_Core_Lib_Router_Test', 'filterAddRoute']);

        $dispatch_params = [
            'routes' => [],
            'web_path' => '/added/by/filter',
        ];

        $match_res = $this->router_obj->dispatch($dispatch_params);

        $filter_removed = Dj_App_Hooks::removeFilter(Dj_App_Core_Lib_Router::FILTER_ROUTES, ['Dj_App_Core_Lib_Router_Test', 'filterAddRoute']);
        $this->assertNotEmpty($filter_removed, 'the routes filter was not removed');

        $this->assertTrue($match_res->isSuccess());
        $this->assertSame('/added/by/filter', $match_res->route, 'a route is known by its pattern');
        $this->assertSame('served ', $match_res->output, 'the added route ran too, not just matched');
    }

    /**
     * The decision is open once it is made, so a path that matched nothing can still be
     * answered rather than refused.
     */
    public function testDispatchLetsTheMatchFilterAnswerAnUnmatchedPath()
    {
        Dj_App_Hooks::addFilter(Dj_App_Core_Lib_Router::FILTER_MATCH, ['Dj_App_Core_Lib_Router_Test', 'filterClaimMatch']);

        $dispatch_params = [
            'routes' => [ '/dl/{name}' => ['Dj_App_Core_Lib_Router_Test', 'handleWithString'], ],
            'web_path' => '/claimed/by/filter',
        ];

        $match_res = $this->router_obj->dispatch($dispatch_params);

        $filter_removed = Dj_App_Hooks::removeFilter(Dj_App_Core_Lib_Router::FILTER_MATCH, ['Dj_App_Core_Lib_Router_Test', 'filterClaimMatch']);
        $this->assertNotEmpty($filter_removed, 'the match filter was not removed');

        $this->assertTrue($match_res->isSuccess());
        $this->assertSame('claimed', $match_res->route);
    }

    /**
     * Adds a route the caller never listed.
     * @param array $routes
     * @param array $ctx
     * @return array
     */
    public static function filterAddRoute($routes, $ctx = [])
    {
        $routes['/added/by/filter'] = ['Dj_App_Core_Lib_Router_Test', 'handleWithString'];

        return $routes;
    }

    /**
     * Answers with a Result, carrying back what it was handed so the test can see the
     * handler ran with the matched params.
     * @param array $params
     * @return Dj_App_Result
     */
    public static function handleWithResult($params = [])
    {
        $res_obj = new Dj_App_Result();
        $res_obj->handled_name = empty($params['name']) ? '' : $params['name'];
        $res_obj->status(true);

        return $res_obj;
    }

    /**
     * Answers with something that is not a Result, the way a handler that renders would.
     * @param array $params
     * @return string
     */
    public static function handleWithString($params = [])
    {
        $name = empty($params['name']) ? '' : $params['name'];
        $served = 'served ' . $name;

        return $served;
    }

    /**
     * Turns a miss into a hit.
     * @param Dj_App_Result $match_res
     * @param array $ctx
     * @return Dj_App_Result
     */
    public static function filterClaimMatch($match_res, $ctx = [])
    {
        if ($match_res->isError()) {
            $match_res->route = 'claimed';
            $match_res->params = [];
            $match_res->status(true);
        }

        return $match_res;
    }
}
