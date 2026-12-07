<?php

namespace totum\moduls\MCP;

use totum\common\errorException;
use totum\common\User;
use totum\config\Conf;

/**
 * One request at a time for an account: an agent that sends 5–20 parallel requests (a script, parallel tool calls)
 * kills the performance of the database. Parallel requests wait in a queue of QUEUE places and are executed one by one in the order of coming;
 * a request for which there is no place (or which waited longer than WAIT) is rejected with "one request at a time".
 *
 * The state is the global variable of the core `<login>_mcp_block` (login of the user of the agent; globVar — out of the transactions,
 * common for HTTP and stdio processes): false — free, {run: {id, tool, time, host, pid} | null, queue: [{id, tool, seen, host, pid}, …]}.
 * The check and the write are done under `block` of the variable, like the overlay control of crons
 * (table crons, field do_it_now, branch ttm__overlay_control).
 */
class MCPCallLock
{
    protected const VAR_SUFFIX = '_mcp_block';
    /* Seconds of the block of the variable for "check + write"; the write and block: false take it off at once */
    protected const BLOCK = 5;
    /* Places in the queue: requests waiting for the running one */
    protected const QUEUE = 5;
    /* Seconds a request waits in the queue: an agent waits that long for an answer, a longer wait means that something is wrong */
    protected const WAIT = 10;
    /* A waiting request looks at the variable (a read without the block) every POLL microseconds, confirms its place every BEAT seconds;
       a place not confirmed for PLACE_STALE seconds is of a killed process (of another host: a process of this host is checked by its pid) */
    protected const POLL = 200000;
    protected const BEAT = 2;
    protected const PLACE_STALE = 10;

    /* Name of the variable while the mark of the running request is ours */
    protected ?string $name = null;
    /* Name of the variable while we have a place in the queue */
    protected ?string $queued = null;
    protected ?string $id = null;
    protected ?Conf $Config = null;
    protected bool $shutdownRegistered = false;

    public static function varName(User $User): string
    {
        return $User->getVar('login') . static::VAR_SUFFIX;
    }

    /**
     * A killed process (kill -9, OOM) leaves its mark: it is not trusted when it is older than the time limit of a script
     * (the same limit + 5 is the timeout of the database session, see ConfParent::getSql)
     */
    public static function staleSeconds(Conf $Config): int
    {
        return $Config::$timeLimit + 5;
    }

    /**
     * A pid means something only within its host and its pid namespace (containers); null — the process can not be checked
     */
    protected static function host(): ?string
    {
        if (!function_exists('posix_kill') || !($ns = @readlink('/proc/self/ns/pid'))) {
            return null;
        }
        return gethostname() . '/' . $ns;
    }

    /**
     * The process of the mark (of this host) does not exist: a stdio server killed in the middle of a call (the client was closed).
     * A php-fpm worker lives on after the request — there only the time of the mark works
     */
    protected static function isProcessDead(array $mark): bool
    {
        return !empty($mark['pid']) && !empty($mark['host']) && $mark['host'] === static::host()
            && !posix_kill((int)$mark['pid'], 0) && posix_get_last_error() === 3 /* ESRCH: no such process */;
    }

    protected static function process(): array
    {
        return ['host' => static::host(), 'pid' => getmypid()];
    }

    /**
     * Value of the variable → [running request | null, queue] without the marks of dead processes
     */
    protected static function state(mixed $value, Conf $Config): array
    {
        $run = is_array($value) && is_array($value['run'] ?? null) ? $value['run'] : null;
        if ($run && (time() - (int)($run['time'] ?? 0) > static::staleSeconds($Config) || static::isProcessDead($run))) {
            $run = null;
        }
        $queue = is_array($value) && is_array($value['queue'] ?? null) ? $value['queue'] : [];
        return [$run, array_values(array_filter($queue, fn($place) => is_array($place) && time() - (int)($place['seen'] ?? 0) <= static::PLACE_STALE && !static::isProcessDead($place)))];
    }

    /**
     * The write takes the block off
     */
    protected static function write(Conf $Config, string $name, ?array $run, array $queue): void
    {
        $Config->globVar($name, ['value' => $run || $queue ? ['run' => $run, 'queue' => $queue] : false]);
    }

    protected static function blockedState(Conf $Config, string $name): array
    {
        $value = $Config->globVar($name, ['block' => static::BLOCK]);
        if ($value === null) {
            /* no variable yet: there is no row to block — create it and block */
            $Config->globVar($name, ['default' => false]);
            $value = $Config->globVar($name, ['block' => static::BLOCK]);
        }
        return static::state($value, $Config);
    }

    /**
     * Returns when it is the turn of the request (at once if nothing is running)
     *
     * @throws errorException no place in the queue / the request waited too long — it must not be executed
     */
    public function acquire(Conf $Config, User $User, string $tool): void
    {
        if ($this->name !== null) {
            /* the same call is repeated after tableSaveOrDeadLockException */
            return;
        }
        $name = static::varName($User);
        $this->id = bin2hex(random_bytes(8));
        $this->Config = $Config;
        if (!$this->shutdownRegistered) {
            /* fatal error / time limit of the script: finally of the call is not executed */
            $this->shutdownRegistered = true;
            register_shutdown_function(fn() => $this->release());
        }
        $isMine = fn($place) => ($place['id'] ?? null) === $this->id;
        $start = microtime(true);
        $beat = 0;

        while (true) {
            $waited = (int)(microtime(true) - $start);
            if ($this->queued !== null) {
                /* waiting: the block is taken only for our turn, the confirmation of the place and the end of the wait */
                [$run, $queue] = static::state($Config->globVar($name), $Config);
                if (($run || !$queue || !$isMine($queue[0])) && $waited < static::WAIT && time() - $beat < static::BEAT) {
                    usleep(static::POLL);
                    continue;
                }
            }

            [$run, $queue] = static::blockedState($Config, $name);
            $place = array_find_key($queue, $isMine);

            if (!$run && ($place === 0 || ($place === null && !$queue))) {
                if ($place === 0) {
                    array_shift($queue);
                }
                static::write($Config, $name, ['id' => $this->id, 'tool' => $tool, 'time' => time()] + static::process(), $queue);
                $this->queued = null;
                $this->name = $name;
                return;
            }

            $running = $run ? 'The request ' . ($run['tool'] ?? '') . ' of this account (' . $User->getVar('login') . '), started '
                . max(0, time() - (int)($run['time'] ?? 0)) . ' sec ago, is still running. ' : '';
            $advice = 'This request was NOT executed: send it again after the answers to the previous requests. '
                . 'Do not send requests in parallel (parallel tool calls, scripts with concurrent requests) — the next request only after the answer to the previous one.';

            if ($this->queued !== null && $waited >= static::WAIT) {
                if ($place !== null) {
                    unset($queue[$place]);
                }
                static::write($Config, $name, $run, array_values($queue));
                $this->queued = null;
                throw new errorException('Parallel requests are executed one at a time for an account: this request waited ' . $waited . ' sec in the queue '
                    . 'and its turn has not come. ' . $running . $advice);
            }
            if ($place === null) {
                if (count($queue) >= static::QUEUE) {
                    $Config->globVar($name, ['block' => false]);
                    $this->queued = null;
                    throw new errorException('Too many parallel requests — one request at a time for an account, and ' . static::QUEUE
                        . ' more are already waiting in the queue. ' . $running . $advice);
                }
                $queue[] = ['id' => $this->id, 'tool' => $tool, 'seen' => time()] + static::process();
                $this->queued = $name;
            } else {
                $queue[$place]['seen'] = time();
            }
            static::write($Config, $name, $run, $queue);
            $beat = time();
            usleep(static::POLL);
        }
    }

    /**
     * Takes off our mark of the running request / our place in the queue
     */
    public function release(): void
    {
        if (($name = $this->name ?? $this->queued) === null) {
            return;
        }
        $this->name = $this->queued = null;
        try {
            $value = $this->Config->globVar($name, ['block' => static::BLOCK]);
            if ($value === null) {
                return;
            }
            [$run, $queue] = static::state($value, $this->Config);
            if ($run && ($run['id'] ?? null) === $this->id) {
                /* a mark taken as stale by another request is not ours to take off */
                $run = null;
            }
            static::write($this->Config, $name, $run, array_values(array_filter($queue, fn($place) => ($place['id'] ?? null) !== $this->id)));
        } catch (\Throwable $e) {
            /* the mark stays until staleSeconds / PLACE_STALE */
            error_log('MCP: the mark of the request in ' . $name . ' is not taken off: ' . $e->getMessage());
        }
    }
}
