<?php

declare(strict_types=1);

namespace Tests\Feature\V2;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PDOException;
use RuntimeException;
use Tests\Fixtures\V2\TestGreetingWorkflow;
use Tests\TestCase;
use Workflow\V2\Enums\RunStatus;
use Workflow\V2\Enums\TaskStatus;
use Workflow\V2\Enums\TaskType;
use Workflow\V2\Jobs\RunActivityTask;
use Workflow\V2\Jobs\RunWorkflowTask;
use Workflow\V2\Models\ActivityExecution;
use Workflow\V2\Models\WorkflowFailure;
use Workflow\V2\Models\WorkflowRun;
use Workflow\V2\Models\WorkflowTask;
use Workflow\V2\Support\TransactionFailure;
use Workflow\V2\WorkflowStub;

final class V2TransactionFailureTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Carbon::setTestNow('2026-12-01T00:00:00Z');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function testADeadlockWhileSchedulingAnActivityRetriesTheTaskInsteadOfFailingTheRun(): void
    {
        $stub = WorkflowStub::make(TestGreetingWorkflow::class, 'deadlock-schedule');
        $stub->start('Ada');
        $runId = $stub->runId();
        $this->assertNotNull($runId);

        $deadlocks = 0;
        Event::listen('eloquent.creating: ' . ActivityExecution::class, static function () use (&$deadlocks): void {
            if (++$deadlocks > 1) {
                return;
            }

            // InnoDB rolls the whole transaction back when it picks a deadlock victim.
            DB::connection()->getPdo()->rollBack();

            throw new PDOException('SQLSTATE[40001]: Deadlock found when trying to get lock', 40001);
        });

        $this->runReadyTask($runId, TaskType::Workflow);
        if ($deadlocks === 1) {
            // No driver retry inside the task: the task was released, not failed.
            $task = $this->readyTask($runId, TaskType::Workflow);
            $this->assertSame(1, $task->repair_count);
            $this->assertStringContainsString('Deadlock found', (string) $task->last_error);
            Carbon::setTestNow($task->available_at);
            $this->runReadyTask($runId, TaskType::Workflow);
        }

        $this->assertSame(0, WorkflowFailure::query()->where('workflow_run_id', $runId)->count());
        $this->assertNotSame(RunStatus::Failed, WorkflowRun::query()->findOrFail($runId)->status);

        $this->runReadyTask($runId, TaskType::Activity);
        $this->runReadyTask($runId, TaskType::Workflow);

        $this->assertTrue($stub->refresh()->completed());
        $this->assertSame('Hello, Ada!', $stub->output()['greeting']);
    }

    public function testATransactionFailureIsRecognizedOnlyWhenItEndedTheOpenTransaction(): void
    {
        $connection = DB::connection();
        $deadlock = new PDOException('SQLSTATE[40001]: Deadlock found when trying to get lock', 40001);

        $this->assertFalse(
            TransactionFailure::endedOpenTransaction($deadlock, $connection),
            'Outside a transaction there is nothing to end.',
        );

        $connection->beginTransaction();
        try {
            // A deadlock restored from activity history leaves the live transaction open.
            $this->assertFalse(TransactionFailure::endedOpenTransaction($deadlock, $connection));
            $this->assertFalse(TransactionFailure::endedOpenTransaction(
                new RuntimeException('workflow code failed'),
                $connection,
            ));

            $connection->getPdo()
                ->rollBack();

            $this->assertTrue(TransactionFailure::endedOpenTransaction($deadlock, $connection));
            $this->assertFalse(TransactionFailure::endedOpenTransaction(
                new RuntimeException('workflow code failed'),
                $connection,
            ));
        } finally {
            $connection->rollBack();
        }
    }

    private function readyTask(string $runId, TaskType $type): WorkflowTask
    {
        return WorkflowTask::query()
            ->where('workflow_run_id', $runId)
            ->where('task_type', $type->value)
            ->where('status', TaskStatus::Ready->value)
            ->sole();
    }

    private function runReadyTask(string $runId, TaskType $type): void
    {
        $task = $this->readyTask($runId, $type);
        $job = $type === TaskType::Workflow ? new RunWorkflowTask($task->id) : new RunActivityTask($task->id);

        $this->app->call([$job, 'handle']);
    }
}
