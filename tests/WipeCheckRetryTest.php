<?php
require_once __DIR__ . '/../lib/WipeCheck.class.php';
use PHPUnit\Framework\TestCase;

// Covers the undelivered-text retry behavior. None of this touches MySQL, so the env file is copied into a temp
// directory (the pending state file lives alongside it) and sendText() is stubbed.
final class WipeCheckRetryTest extends TestCase
{
    private $tmpDir;
    private $envFile;

    protected function setUp(): void {
        parent::setUp();

        $this->tmpDir = sys_get_temp_dir() . '/wipecheck-retry-' . uniqid();
        mkdir($this->tmpDir);
        $this->envFile = $this->tmpDir . '/.env.testing';
        copy(__DIR__ . '/../.env.testing', $this->envFile);
    }

    protected function tearDown(): void {
        parent::tearDown();

        foreach (array_diff(scandir($this->tmpDir), ['.', '..']) as $file) {
            unlink($this->tmpDir . '/' . $file);
        }
        rmdir($this->tmpDir);
    }

    // Returns a WipeCheck whose sendText() returns the given results in order, recording each message sent
    private function wipeCheckWithSendResults(array $results, array &$sentMessages) {
        $wipeCheck = $this->getMockBuilder(WipeCheck::class)
            ->setConstructorArgs([$this->envFile])
            ->onlyMethods(['sendText'])
            ->getMock();

        $wipeCheck->method('sendText')->willReturnCallback(function ($message) use (&$results, &$sentMessages) {
            $sentMessages[] = $message;
            return array_shift($results);
        });

        return $wipeCheck;
    }

    private function readPendingState($wipeCheck) {
        return json_decode(file_get_contents($wipeCheck->getPendingStatePath()), true);
    }

    public function test_pendingStatePath_isAlongsideEnvFile() {
        $sent = [];
        $wipeCheck = $this->wipeCheckWithSendResults([], $sent);

        $this->assertEquals($this->tmpDir . '/.wipecheck-pending.json', $wipeCheck->getPendingStatePath());
    }

    public function test_notify_nothingToSend() {
        $sent = [];
        $wipeCheck = $this->wipeCheckWithSendResults([], $sent);

        $this->assertTrue($wipeCheck->notify(null));
        $this->assertEmpty($sent, 'nothing should be sent without a message or pending state');
        $this->assertFileDoesNotExist($wipeCheck->getPendingStatePath());
    }

    public function test_notify_successLeavesNoState() {
        $sent = [];
        $wipeCheck = $this->wipeCheckWithSendResults([true], $sent);

        $this->assertTrue($wipeCheck->notify("alert"));
        $this->assertEquals(["alert"], $sent);
        $this->assertFileDoesNotExist($wipeCheck->getPendingStatePath());
    }

    public function test_notify_failurePersistsState() {
        $sent = [];
        $wipeCheck = $this->wipeCheckWithSendResults([false], $sent);

        $before = time();
        $this->assertFalse($wipeCheck->notify("alert"));

        $state = $this->readPendingState($wipeCheck);
        $this->assertEquals("alert", $state['message']);
        $this->assertEquals(1, $state['attempts']);
        $this->assertGreaterThanOrEqual($before, $state['first_failed_at']);
    }

    public function test_notify_retryOnlyResendsPendingUntilDelivered() {
        $sent = [];
        $wipeCheck = $this->wipeCheckWithSendResults([false, false, true], $sent);

        $wipeCheck->notify("alert");
        $firstFailedAt = $this->readPendingState($wipeCheck)['first_failed_at'];

        // A retry-only run with nothing new still resends, and the original failure time is preserved
        $this->assertFalse($wipeCheck->notify(null));
        $state = $this->readPendingState($wipeCheck);
        $this->assertEquals($firstFailedAt, $state['first_failed_at']);
        $this->assertEquals(2, $state['attempts']);
        $this->assertEquals("alert", $state['message'], 'the stored message should stay the original, not the retry text');

        $this->assertTrue($wipeCheck->notify(null));
        $this->assertFileDoesNotExist($wipeCheck->getPendingStatePath());

        $since = date("M jS @ g:ia", $firstFailedAt);
        $this->assertEquals("alert\n--\nUndelivered since {$since} (1 failed attempts)", $sent[1]);
        $this->assertEquals("alert\n--\nUndelivered since {$since} (2 failed attempts)", $sent[2]);
    }

    public function test_notify_newMessageIsPrependedToPending() {
        $sent = [];
        $wipeCheck = $this->wipeCheckWithSendResults([false, true], $sent);

        $wipeCheck->notify("old alert");
        $since = date("M jS @ g:ia", $this->readPendingState($wipeCheck)['first_failed_at']);

        $this->assertTrue($wipeCheck->notify("new alert"));
        $this->assertEquals("new alert\n--\nUndelivered since {$since} (1 failed attempts):\nold alert", $sent[1]);
        $this->assertFileDoesNotExist($wipeCheck->getPendingStatePath());
    }

    public function test_notify_corruptStateIsIgnored() {
        $sent = [];
        $wipeCheck = $this->wipeCheckWithSendResults([true], $sent);
        file_put_contents($wipeCheck->getPendingStatePath(), "{not json");

        $this->assertTrue($wipeCheck->notify("alert"));
        $this->assertEquals(["alert"], $sent, 'a corrupt state file should not alter or block a fresh alert');
        $this->assertFileDoesNotExist($wipeCheck->getPendingStatePath());
    }
}
