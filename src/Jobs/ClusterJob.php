<?php

declare(strict_types=1);

namespace CI4Cluster\Jobs;

use CI4Cluster\Cluster;
use CodeIgniter\Queue\BaseJob;
use CodeIgniter\Queue\Interfaces\JobInterface;
use Throwable;

/**
 * Every operation that can fail runs as one of these.
 *
 * Periodic jobs are queued again by the next cycle, so they are
 * not retried by the queue and do not fill the failed jobs table. One-off jobs
 * ($untilDone) queue themselves again until they succeed. Long jobs work for
 * Config\Cluster::$jobBudget seconds and go on in the next run.
 */
abstract class ClusterJob extends BaseJob implements JobInterface
{
    public const NAME = '';

    protected bool $untilDone = false;

    /**
     * @return bool true = not finished: run again, with $this->data as it is now
     */
    abstract protected function handle(Cluster $cluster): bool;

    public function process()
    {
        $cluster = service('cluster');

        // Tells requeueStuck() that a worker is alive on this job
        $mark = $cluster->directory() . 'job-' . static::NAME . '.running';
        @touch($mark);

        try {
            if ($this->handle($cluster)) {
                $cluster->queue(static::NAME, array_diff_key($this->data, ['attempt' => 0]));
            }
        } catch (Throwable $e) {
            $attempt = (int) ($this->data['attempt'] ?? 1);
            log_message('warning', 'cluster: job {job} failed (attempt {attempt}): {message}', [
                'job' => static::NAME, 'attempt' => $attempt, 'message' => $e->getMessage(),
            ]);

            if ($this->untilDone) {
                if ($attempt >= $cluster->config->jobMaxAttempts) {
                    throw $e; // lands in queue_jobs_failed
                }

                $cluster->queue(static::NAME, ['attempt' => $attempt + 1] + $this->data, $cluster->config->jobRetryDelay);
            }
        } finally {
            @unlink($mark);
        }
    }
}
