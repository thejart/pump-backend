<?php
require_once __DIR__ . '/BaseShit.class.php';

class WipeCheck extends BaseShit {
    const SUMMARY_TEXT_CADENCE_IN_DAYS = 7;
    const PENDING_STATE_FILENAME = '.wipecheck-pending.json';

    /** @var bool */
    private $isAnAlert = false;
    /** @var array */
    private $notifications = [];
    /** @var int */
    private $hour;
    /** @var int */
    private $day;
    /** @var bool */
    private $debug = false;
    /** @var string */
    private $pendingStatePath;

    public function __construct($envFile) {
        error_log("Wipe log: " . date('Y-m-d H:i:s'));

        parent::__construct($envFile, true);
        // Undelivered texts are tracked on disk rather than in MySQL, since "MySQL is down" is itself an alert
        $this->pendingStatePath = dirname($envFile) . '/' . self::PENDING_STATE_FILENAME;
        $this->hour = (int)date("H"); // 00 through 23
        $this->day = (int)date("N");  // 1 through 7, Mon through Sun
    }

    public function shouldText() {
        $this->notifications = [];

        if ($this->debug) {
            $this->notifications[] = "This is a test";
        }

        if ($this->isMysqlDown) {
            $this->isAnAlert = true;
            $this->notifications[] = "MySQL is down!";
            return true;
        }

        // If this is a weekly job run, prepare a summary message and exit method
        if ($this->day == 6 && $this->hour < 12) {
			//$this->notifications[] = $this->getOldMessage();
			$this->notifications[] = $this->getWeeklyMessage();

            error_log("[Notifying] " . implode("; ", $this->notifications));
            return true;
        }

        // ...otherwise we're checking for alert-worthy events since the last, relatively frequent job run
        $healthCheckCount = $this->numberOfHealthChecksInLastXHours(self::CRONJOB_CADENCE_IN_HOURS);

        // The healthcheck occurs hourly, the cron'd wipecheck job runs every 12 hours.
        // Taking the nano's imprecise clock into account, we should expect at least 11 checks
        if ($healthCheckCount < self::HEALTHCHECK_COUNT_THRESHOLD) {
            $this->notifications[] = "Too few healthchecks (only {$healthCheckCount} in the past " . self::CRONJOB_CADENCE_IN_HOURS . " hours)";
            $this->isAnAlert = true;
        }

        // An active vacation suppresses the no-pumping alert (no household activity is expected to fill the basin),
        // but intentionally leaves the healthcheck and MySQL-down alerts active so we still know the monitor is alive.
        if (!$this->hasHadRecentPumping() && !$this->hasActiveVacation()) {
            $this->notifications[] = "No recent pump events in the past " . self::NO_PUMPING_THRESHOLD_IN_DAYS . " days";
            $this->isAnAlert = true;
        }

        // Log alert notifications
        if (!empty($this->notifications)) {
            if ($this->isAnAlert) {
                error_log("[ALERTING] " . implode("; ", $this->notifications));
            } else {
                error_log("[Notifying] " . implode("; ", $this->notifications));
            }
        }

        return $this->isAnAlert;
    }

    public function getMessage() {
        if ($this->isAnAlert) {
            return "[POOP ALERT!]\n" . implode('; ', $this->notifications);
        } else {
            return "[weekly summary]\n" . implode('; ', $this->notifications);
        }
    }

    // Sends the given message (or null if there's nothing new to report), folding in any previously undelivered
    // message. A failed send is persisted so the next run (or a --retry-only run) tries again; a successful send
    // clears it. Returns true if there was nothing to send or the send succeeded.
    public function notify(?string $message) : bool {
        $pending = $this->loadPendingState();
        if (is_null($message) && is_null($pending)) {
            return true;
        }

        $outgoing = is_null($pending) ? $message : $this->buildRetryMessage($message, $pending);

        if ($this->sendText($outgoing)) {
            $this->clearPendingState();
            return true;
        }

        $this->savePendingState([
            'first_failed_at' => $pending['first_failed_at'] ?? time(),
            'attempts' => ($pending['attempts'] ?? 0) + 1,
            'message' => $pending['message'] ?? $message,
        ]);
        error_log("[UNDELIVERED] text failed to send; will retry on the next run");
        return false;
    }

    public function getPendingStatePath() : string {
        return $this->pendingStatePath;
    }

    private function buildRetryMessage(?string $message, array $pending) : string {
        $since = date("M jS @ g:ia", $pending['first_failed_at']);
        $note = "Undelivered since {$since} ({$pending['attempts']} failed attempts)";

        if (is_null($message) || $message === $pending['message']) {
            return "{$pending['message']}\n--\n{$note}";
        }

        return "{$message}\n--\n{$note}:\n{$pending['message']}";
    }

    private function loadPendingState() : ?array {
        if (!file_exists($this->pendingStatePath)) {
            return null;
        }

        $state = json_decode((string)@file_get_contents($this->pendingStatePath), true);
        if (!is_array($state) || !isset($state['first_failed_at'], $state['attempts'], $state['message'])) {
            // Never let a corrupt state file block a fresh alert
            error_log("Ignoring unreadable pending text state in {$this->pendingStatePath}");
            return null;
        }

        return $state;
    }

    private function savePendingState(array $state) : void {
        // Write-then-rename so a crash mid-write can't leave a corrupt state file
        $tmpPath = $this->pendingStatePath . '.tmp';
        if (@file_put_contents($tmpPath, json_encode($state)) === false || !@rename($tmpPath, $this->pendingStatePath)) {
            error_log("Unable to persist pending text state to {$this->pendingStatePath}");
        }
    }

    private function clearPendingState() : void {
        if (file_exists($this->pendingStatePath)) {
            @unlink($this->pendingStatePath);
        }
    }

	private function getOldMessage() : string {
		$numberOfEventsInLastWeek = count($this->getXDaysOfRecentEvents(self::SUMMARY_TEXT_CADENCE_IN_DAYS));
		$totalReboots = $this->getRebootCountInXDays(self::SUMMARY_TEXT_CADENCE_IN_DAYS);
		$cycleStats = $this->getRecentCycleStats();

		return "{$totalReboots} reboots and {$numberOfEventsInLastWeek} pump events this week.\n" .
			"{$cycleStats['daysBetweenReboots']} days between recent reboots after {$cycleStats['eventCount']} events";
	}

	private function getWeeklyMessage() : string {
		$healthAndStartupChecks = 0;
		$events = $this->getXDaysOfRecentEvents(self::SUMMARY_TEXT_CADENCE_IN_DAYS);
		foreach ($events as $event) {
			if ($event->type == self::EVENT_TYPE_HEALTHCHECK || $event->type == self::EVENT_TYPE_STARTUP) {
				$healthAndStartupChecks++;
			}
		}

		$uptime = sprintf("%.1f%%",100 * $healthAndStartupChecks / (self::SUMMARY_TEXT_CADENCE_IN_DAYS * 24));
		$totalReboots = $this->getRebootCountInXDays(self::SUMMARY_TEXT_CADENCE_IN_DAYS);
		$lastRebootTimestamp = $this->getMostRecentEventsOfEachType()[self::EVENT_TYPE_STARTUP];
		$lastRebootString = date("jS @ g:ia", strtotime($lastRebootTimestamp));

		$message = "{$uptime} uptime with {$totalReboots} reboots. Last rebooted on the {$lastRebootString}";

		$vacationEndDate = $this->getActiveVacationEndDate();
		if (!is_null($vacationEndDate)) {
			$message .= "\nOn vacation until " . date("M jS", strtotime($vacationEndDate));
		}

		return $message;
	}
}
