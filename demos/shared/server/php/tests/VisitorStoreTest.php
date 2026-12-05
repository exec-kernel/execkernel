<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;
use Showcase\Infrastructure\VisitorStore;

require_once dirname(__DIR__).'/VisitorStore.php';

final class VisitorStoreTest extends TestCase
{
    public function testOwnershipAndReset(): void
    {
        $db = new PDO('sqlite::memory:');
        $store = new VisitorStore($db, 100, 4);
        $a = $store->open(null, 1000);
        $b = $store->open(null, 1000);
        self::assertNotSame($a['workspace'], $b['workspace']);
        self::assertSame($a['workspace'], $store->open($a['token'], 1001)['workspace']);
        self::assertFalse($store->open($a['token'], 1001)['created']);
        self::assertNotSame($a['token'], $db->query('SELECT token_hash FROM visitors LIMIT 1')->fetchColumn());
        $handle = $store->claim($a['token'],'synthetic-engine-session','graph-a',1001);
        self::assertSame('synthetic-engine-session',$store->lookup($a['token'],$handle,'graph-a',1002));
        self::assertNull($store->lookup($b['token'],$handle,'graph-a',1002));
        self::assertNull($store->lookup($a['token'],$handle,'graph-b',1002));
        $store->forget($b['token'],$handle);
        self::assertSame('synthetic-engine-session',$store->lookup($a['token'],$handle,'graph-a',1002));
        try {
            $store->reset($a['token'],1003);
            self::fail('Reset must not discard outstanding engine ownership');
        } catch (PDOException $expected) {
            self::assertSame('synthetic-engine-session',$store->lookup($a['token'],$handle,'graph-a',1003));
        }
        $store->forget($a['token'],$handle);
        self::assertNull($store->lookup($a['token'],$handle,'graph-a',1004));
        $fresh=$store->reset($a['token'],1004);
        self::assertNotSame($a['workspace'],$fresh['workspace']);
        self::assertSame($b['workspace'],$store->open($b['token'],1005)['workspace']);
        self::assertNotSame($a['workspace'],$store->open($a['token'],1005)['workspace']);
    }

    public function testExpiryCapacityAndPreservedMappings(): void
    {
        $db = new PDO('sqlite::memory:');
        $store = new VisitorStore($db,10,2);
        $a=$store->open(null,100);
        $handle=$store->claim($a['token'],'engine-a','graph-a',101);
        $b=$store->open(null,100);
        try { $store->open(null,102); self::fail('Expected capacity error'); }
        catch (RuntimeException $expected) { self::assertSame('Workspace capacity reached',$expected->getMessage()); }
        self::assertNull($store->lookup($a['token'],$handle,'graph-a',110));
        $c=$store->open($b['token'],110);
        self::assertNotSame($b['workspace'],$c['workspace']);
        self::assertSame(1,(int)$db->query('SELECT COUNT(*) FROM owned_sessions')->fetchColumn());
        $store->forget($a['token'],$handle);
        $store->open(null,111);
        self::assertSame(0,(int)$db->query('SELECT COUNT(*) FROM owned_sessions')->fetchColumn());
    }

    public function testPersistentWorkspace(): void
    {
        $file=tempnam(sys_get_temp_dir(),'showcase-test-');
        try {
            $a=(new VisitorStore(new PDO('sqlite:'.$file),10))->open(null,100);
            $b=(new VisitorStore(new PDO('sqlite:'.$file),10))->open($a['token'],101);
            self::assertSame($a['workspace'],$b['workspace']);
        } finally { unlink($file); }
    }
}
