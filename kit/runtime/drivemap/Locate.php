<?php
/* Locate: read a drive for some seconds so its activity light flashes, to find the drive in its bay. Read-only: dd from the
 * drive into /dev/null with O_DIRECT, so every read reaches the drive and not the page cache. Nothing is written anywhere
 * but the state file and the empty lock file beside it (both in RAM). One drive at a time on the whole server, for every plugin built with this kit (one state file).
 *
 *   $loc = new DriveLocate();                      // or ['root' => captured tree, 'state' => file, 'run' => callable for tests]
 *   $loc->start('sdk', $standby, $confirmed);      // ['ok' => true, 'device' => 'sdk', 'seconds' => 20] | ['ok' => false, 'error' => ..., 'confirm' => true?]
 *                                                  //   | ['ok' => false, 'error' => ..., 'running' => true, 'device' => 'sdk', 'pid' => ...] (started, state not written, not ended yet)
 *   $loc->status();                                // ['running' => true, 'device' => 'sdk', 'left' => 12] | ['running' => false]
 *   $loc->stop();                                  // ['ok' => true, 'running' => false] | ['ok' => false, 'error' => ..., 'running' => true, ...] (the read has not ended)
 *
 * Requests are handled by more than one process, so a start and a stop hold a lock (the state file's name + ".lock").
 *
 * A drive in standby is only read when the caller says the user agreed ($confirmed): the read spins it up. PHP 7.4 and newer. */

if (!class_exists('DriveLocate')) {

class DriveLocate {
  const SECONDS = 20;
  const KILL_AFTER = 2;   // s after TERM (the end of the time, or Stop) at which a read that is still there is killed
  const NAME = '/^(sd[a-z]{1,3}|hd[a-z]{1,3}|vd[a-z]{1,3}|nvme\d{1,3}n\d{1,3})$/';
  private $root;
  private $state;
  private $run;
  private $wait;
  private $lock = null;

  public function __construct(array $opt = []) {
    $this->root = rtrim((string)($opt['root'] ?? (getenv('DRIVEMAP_ROOT') ?: '')), '/');
    $this->state = (string)($opt['state'] ?? '/var/run/drivemap/locate.json');
    $this->wait = (float)($opt['wait'] ?? 6);   // s a start or a stop waits for another request's start or stop (a stop takes up to KILL_AFTER + 1.5 s)
    $this->run = $opt['run'] ?? function (string $node, int $secs): int {
      return (int)exec('setsid timeout -k ' . self::KILL_AFTER . ' ' . $secs . ' dd if=' . escapeshellarg($node) . ' of=/dev/null bs=1M iflag=direct status=none </dev/null >/dev/null 2>&1 & echo $!');
    };
  }

  public function status(): array {
    [$st, $s] = $this->read();
    if ($s !== null && !$st['running']) $this->forget($s);
    return $st;
  }

  /* What the state file says, checked against the process it names: [the answer of status(), the state or null].
   * The state counts for as long as its process is the read, also past the time: a read that is alive is never forgotten. */
  private function read(): array {
    $s = json_decode((string)@file_get_contents($this->state), true);
    if (!is_array($s) || !is_int($s['pid'] ?? null) || $s['pid'] < 2 || !preg_match(self::NAME, (string)($s['device'] ?? ''))) return [['running' => false], null];
    if (!$this->alive($s['pid'], $s['device'])) return [['running' => false, 'last' => $s['device']], $s];
    return [['running' => true, 'device' => $s['device'], 'left' => max(0, self::SECONDS - (time() - (int)($s['started'] ?? 0)))], $s];
  }

  /* Is process $pid still the read of $dev? */
  private function alive(int $pid, string $dev): bool {
    for ($i = 0; ; $i++) {   // a process that is just becoming the read (exec) has no command line for a moment; one that ended has none for good
      $cmd = (string)@file_get_contents("/proc/$pid/cmdline");
      if (rtrim($cmd, "\0") !== '' || $i >= 15 || !is_dir("/proc/$pid")) break;
      usleep(10000);
    }
    return strpos($cmd, 'timeout') !== false && strpos($cmd, "/$dev") !== false;
  }

  /* After TERM: wait until the read has ended, at most its kill time and a little more (the time a stop waits too). */
  private function ended(int $pid, string $dev): bool {
    for ($i = 0; $i < (self::KILL_AFTER + 1) * 10 + 5 && $this->alive($pid, $dev); $i++) usleep(100000);
    return !$this->alive($pid, $dev);
  }

  /* One request at a time decides about the read: a start holds this lock from its idle check to the state it writes, a
   * stop from its signal to the state it removes. The file is opened close-on-exec (e), so the read, a child of the
   * request, does not get the lock; the kernel drops it when the request's process ends, however it ends.
   * null: this request holds the lock now; else the reason it does not. */
  private function lock(float $wait): ?string {
    @mkdir(dirname($this->state), 0755, true);
    $fh = @fopen($this->state . '.lock', 'ce');
    if (!$fh) return 'Locate cannot keep its state in ' . dirname($this->state) . '.';
    $until = microtime(true) + $wait;
    while (!@flock($fh, LOCK_EX | LOCK_NB)) {
      if (microtime(true) >= $until) { fclose($fh); return 'Another Locate request is still being handled. Try again in a moment.'; }
      usleep(50000);
    }
    $this->lock = $fh;
    return null;
  }

  private function unlock(): void {
    if ($this->lock === null) return;
    @flock($this->lock, LOCK_UN); @fclose($this->lock);
    $this->lock = null;
  }

  /* Remove the state file, but only the state this request read (same process, same start): a newer one is another
   * request's. Without the lock nothing is removed: a start or a stop is at work then and leaves the file right. */
  private function forget(array $s): void {
    $mine = $this->lock === null;
    if ($mine && $this->lock(0) !== null) return;
    $now = json_decode((string)@file_get_contents($this->state), true);
    if (is_array($now) && ($now['pid'] ?? null) === $s['pid'] && ($now['started'] ?? null) === ($s['started'] ?? null)) @unlink($this->state);
    if ($mine) $this->unlock();
  }

  /* the state goes to its place whole or not at all, and the caller learns which */
  private function write(array $s): bool {
    $json = (string)json_encode($s);
    $tmp = $this->state . '.' . getmypid() . '.new';
    if (@file_put_contents($tmp, $json) !== strlen($json) || !@rename($tmp, $this->state)) { @unlink($tmp); return false; }
    return true;
  }

  private function signal(int $pid, int $sig): void {
    if ($pid < 2) return;
    if (function_exists('posix_kill')) @posix_kill($pid, $sig);
    else @exec('kill -' . $sig . ' ' . $pid);
  }

  public function start(string $dev, bool $standby, bool $confirmed): array {
    if (!preg_match(self::NAME, $dev) || !is_dir($this->root . "/sys/block/$dev")) return ['ok' => false, 'error' => 'No such drive.'];
    $err = $this->lock($this->wait);
    if ($err !== null) return ['ok' => false, 'error' => $err];
    try {
      $st = $this->status();
      if ($st['running']) return ['ok' => false, 'error' => "Another drive is being located ({$st['device']}). Stop it first, or wait {$st['left']} s."];
      if ($standby && !$confirmed) return ['ok' => false, 'confirm' => true, 'error' => "$dev is in standby. Locating it spins it up."];
      $node = $this->root . "/dev/$dev";
      if (!file_exists($node) || ($this->root === '' && filetype($node) !== 'block')) return ['ok' => false, 'error' => "$dev has no device node to read."];
      $pid = ($this->run)($node, self::SECONDS);
      if ($pid <= 0) return ['ok' => false, 'error' => 'The read could not be started.'];
      if (!$this->write(['device' => $dev, 'pid' => $pid, 'started' => time()])) {
        // without its state nobody could see or stop this read: end it, and keep the lock until it has ended, so that no
        // other request starts a second read meanwhile
        $this->signal($pid, 15);
        $where = dirname($this->state);
        if ($this->ended($pid, $dev)) return ['ok' => false, 'error' => "The read was not started: its state could not be written to $where."];
        return ['ok' => false, 'error' => "The read of $dev was started but its state could not be written to $where, and it has not ended yet. It ends by itself within " . self::SECONDS . ' s.', 'running' => true, 'device' => $dev, 'pid' => $pid];
      }
      return ['ok' => true, 'device' => $dev, 'seconds' => self::SECONDS];
    } finally {
      $this->unlock();
    }
  }

  /* ['ok' => true, 'running' => false] once no read runs. A read that is still alive after the signal and its kill time
   * stays in the state: ['ok' => false, 'error' => ..., 'running' => true, 'device' => ..., 'left' => ...]. */
  public function stop(): array {
    $err = $this->lock($this->wait);
    if ($err !== null) return ['ok' => false, 'error' => $err] + $this->read()[0];
    try {
      [$st, $s] = $this->read();
      if ($st['running']) {
        $this->signal($s['pid'], 15);   // timeout passes the signal on to dd, and kills it KILL_AFTER s later if it is still there
        for ($i = 0; $i < (self::KILL_AFTER + 1) * 10 + 5 && $this->read()[0]['running']; $i++) usleep(100000);
        $st = $this->read()[0];
        if ($st['running']) return ['ok' => false, 'error' => "The read of {$st['device']} has not ended yet."] + $st;
      }
      if ($s !== null) $this->forget($s);
      return ['ok' => true, 'running' => false];
    } finally {
      $this->unlock();
    }
  }
}

}
