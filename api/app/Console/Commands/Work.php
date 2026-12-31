<?php

namespace App\Console\Commands;

use App\Support\Messages\MessageWorker;
use App\Support\Reviews\ReviewWorker;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The background worker (SPEC, P9 and P10; AI.md, "Flow"): one queue per
 * process, so a slow review never delays a message. It logs in as
 * clintra_worker (the `pgsql_worker` connection), which may execute the job
 * functions and nothing else; each claim commits before anything is called
 * out, and the result is stored by its own call. systemd runs one instance
 * per queue (deploy/systemd/clintra-worker@.service).
 *
 * --once handles at most one job and stops; --selftest checks the login and
 * the queue's functions and claims nothing.
 */
class Work extends Command
{
    protected $signature = 'clintra:work {queue : reviews or messages} {--once} {--selftest} {--idle=2 : seconds to wait when the queue is empty}';

    protected $description = 'Run the background worker for one queue';

    private bool $stopping = false;

    public function handle(ReviewWorker $reviews, MessageWorker $messages): int
    {
        $queue = (string) $this->argument('queue');
        if (! in_array($queue, ['reviews', 'messages'], true)) {
            $this->error('Unknown queue');

            return self::INVALID;
        }
        if ($this->option('selftest')) {
            return $this->selftest($queue);
        }
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, fn () => $this->stopping = true);
            pcntl_signal(SIGINT, fn () => $this->stopping = true);
        }
        $idle = max(1, (int) $this->option('idle'));
        while (! $this->stopping) {
            try {
                $handled = $queue === 'reviews' ? $reviews->runOnce() : $messages->runOnce();
            } catch (Throwable $e) {
                // The class only: a message could carry a query's values.
                $this->error('Worker step failed: '.$e::class);
                $handled = false;
            }
            if ($this->option('once')) {
                break;
            }
            if (! $handled) {
                sleep($idle);
            }
        }

        return self::SUCCESS;
    }

    private function selftest(string $queue): int
    {
        $db = DB::connection('pgsql_worker');
        $user = $db->selectOne('SELECT current_user AS name')->name;
        $functions = $db->selectOne($queue === 'reviews'
            ? "SELECT has_function_privilege('review_claim()', 'EXECUTE') AND has_function_privilege('review_finish(uuid, jsonb)', 'EXECUTE') AS ok"
            : "SELECT has_function_privilege('messages_enqueue(timestamptz)', 'EXECUTE') AND has_function_privilege('messages_claim(timestamptz, text)', 'EXECUTE')"
                ." AND has_function_privilege('messages_finish(uuid, jsonb)', 'EXECUTE')"
                ." AND has_function_privilege('turn_candidates(timestamptz)', 'EXECUTE') AND has_function_privilege('turn_enqueue(timestamptz, uuid, text)', 'EXECUTE')"
                ." AND has_function_privilege('messages_link(uuid, text)', 'EXECUTE') AS ok"
        )->ok;
        if ($user !== 'clintra_worker' || ! $functions) {
            $this->error('Worker selftest failed');

            return self::FAILURE;
        }
        $this->info('Worker selftest passed');

        return self::SUCCESS;
    }
}
