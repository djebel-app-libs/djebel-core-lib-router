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
}
