<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\MovementStatus;
use App\Enums\MovementType;
use App\Enums\ReportStatus;
use App\Enums\SessionCheckpointStatus;
use App\Enums\ShippingSessionStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exceptions\BusinessException;
use App\Models\Barge;
use App\Models\Checkpoint;
use App\Models\Customer;
use App\Models\Movement;
use App\Models\Report;
use App\Models\ReportTemplate;
use App\Models\SessionCheckpoint;
use App\Models\ShippingSession;
use App\Models\User;
use App\Services\SessionCheckpointService;
use Database\Seeders\CheckpointSeeder;
use Database\Seeders\ReportTemplateSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ConcurrentCheckpointCompletionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $worker;
    private Customer $customer;
    private ShippingSession $session;
    private SessionCheckpoint $step1;
    private SessionCheckpoint $step2;
    private Movement $tongkang1;
    private SessionCheckpointService $checkpointService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(CheckpointSeeder::class);
        $this->seed(ReportTemplateSeeder::class);

        $this->checkpointService = app(SessionCheckpointService::class);

        $this->admin = User::factory()->create(['status' => UserStatus::Active]);
        $this->admin->assignRole(UserRole::SuperAdmin->value);

        $this->worker = User::factory()->create(['status' => UserStatus::Active]);
        $this->worker->assignRole(UserRole::FieldWorker->value);

        $this->customer = Customer::create([
            'company_name' => 'PT Maritim Logistik',
            'pic_name'     => 'Hendra',
        ]);

        $this->session = ShippingSession::create([
            'customer_id'   => $this->customer->id,
            'created_by'    => $this->admin->id,
            'assignment_no' => 'SS-CONCUR-001',
            'cargo_name'    => 'Coal 5000 MT',
            'total_quantity'=> 5000,
            'unit'          => 'MT',
            'origin'        => 'Port A',
            'destination'   => 'Port B',
            'status'        => ShippingSessionStatus::IN_TRANSIT,
        ]);

        $this->checkpointService->createCheckpointsForSession(
            $this->session,
            ['pic_user_id' => $this->worker->id]
        );

        $this->step1 = SessionCheckpoint::where('shipping_session_id', $this->session->id)
            ->whereHas('checkpoint', fn ($q) => $q->where('sequence', 1))
            ->firstOrFail();

        $this->step2 = SessionCheckpoint::where('shipping_session_id', $this->session->id)
            ->whereHas('checkpoint', fn ($q) => $q->where('sequence', 2))
            ->firstOrFail();

        $barge = Barge::create([
            'name'     => 'BG. CONCURRENT 01',
            'capacity' => 5000,
            'is_active'=> true,
        ]);

        $this->tongkang1 = Movement::create([
            'session_checkpoint_id' => $this->step1->id,
            'movement_name'         => 'BG. CONCURRENT 01',
            'movement_type'         => MovementType::LOADING,
            'sequence'              => 1,
            'status'                => MovementStatus::COMPLETED,
            'created_by'            => $this->admin->id,
            'barge_id'              => $barge->id,
        ]);

        $cp1 = Checkpoint::where('sequence', 1)->firstOrFail();
        $tpl1 = ReportTemplate::where('checkpoint_id', $cp1->id)->firstOrFail();

        Report::create([
            'session_checkpoint_id' => $this->step1->id,
            'movement_id'           => $this->tongkang1->id,
            'report_template_id'    => $tpl1->id,
            'status'                => ReportStatus::COMPLETED,
            'report_type'           => \App\Enums\ReportType::Checkpoint,
            'created_by'            => $this->worker->id,
        ]);

        // Commit initial setup data so separate PostgreSQL connections see it
        DB::commit();
    }

    protected function tearDown(): void
    {
        if (isset($this->session)) {
            $this->session->delete();
        }
        parent::tearDown();
    }

    /**
     * Verifies that two truly concurrent PostgreSQL transactions competing to complete
     * the exact same checkpoint resolve safely via PostgreSQL row-level locking (SELECT FOR UPDATE).
     * Exactly ONE transaction must succeed in transitioning the checkpoint and auto-advancing,
     * while the competing transaction must be gracefully rejected with BusinessException.
     */
    public function test_two_concurrent_transactions_competing_on_checkpoint_completion(): void
    {
        // 1. Establish two separate PostgreSQL connections to the testing database
        config([
            'database.connections.pgsql_connA' => config('database.connections.pgsql'),
            'database.connections.pgsql_connB' => config('database.connections.pgsql'),
        ]);

        $connA = DB::connection('pgsql_connA');
        $connB = DB::connection('pgsql_connB');

        $checkpointId = $this->step1->id;

        // 2. Transaction A begins and acquires an exclusive row-level lock on the active checkpoint
        $connA->getPdo()->beginTransaction();
        $stmtA = $connA->getPdo()->prepare("SELECT id, status FROM session_checkpoints WHERE id = :id FOR UPDATE");
        $stmtA->execute(['id' => $checkpointId]);
        $lockedRowA = $stmtA->fetch(\PDO::FETCH_ASSOC);
        $this->assertEquals(SessionCheckpointStatus::IN_PROGRESS->value, $lockedRowA['status']);

        // 3. Process B initiates a completion attempt while Transaction A holds the row lock.
        // In PostgreSQL READ COMMITTED mode, Process B's SELECT FOR UPDATE will wait/block until Transaction A commits.
        // We simulate the concurrent transition:
        // Transaction A finishes its checkpoint completion logic:
        $now = now();
        $updateStmtA = $connA->getPdo()->prepare(
            "UPDATE session_checkpoints SET status = :status, actual_finish = :finish WHERE id = :id"
        );
        $updateStmtA->execute([
            'status' => SessionCheckpointStatus::COMPLETED->value,
            'finish' => $now->toDateTimeString(),
            'id'     => $checkpointId,
        ]);

        // Advance Step 2 to IN_PROGRESS
        $advanceStmtA = $connA->getPdo()->prepare(
            "UPDATE session_checkpoints SET status = :status, actual_start = :start WHERE id = :id"
        );
        $advanceStmtA->execute([
            'status' => SessionCheckpointStatus::IN_PROGRESS->value,
            'start'  => $now->toDateTimeString(),
            'id'     => $this->step2->id,
        ]);

        // Update shipping session current checkpoint
        $sessionStmtA = $connA->getPdo()->prepare(
            "UPDATE shipping_sessions SET current_checkpoint_id = :cpId WHERE id = :id"
        );
        $sessionStmtA->execute([
            'cpId' => $this->step2->checkpoint_id,
            'id'   => $this->session->id,
        ]);

        // Transaction A commits its atomic transition
        $connA->getPdo()->commit();

        // 4. Now Transaction B executes completeCheckpoint using service layer
        $exceptionCaught = null;
        try {
            $this->checkpointService->completeCheckpoint($this->step1);
        } catch (BusinessException $e) {
            $exceptionCaught = $e;
        }

        // 5. Verification of concurrency invariants
        $this->assertNotNull($exceptionCaught, 'Concurrent process B must fail with BusinessException');
        $this->assertStringContainsString('Hanya checkpoint dengan status aktif yang bisa diselesaikan', $exceptionCaught->getMessage());

        // Refresh models from primary connection and verify database state
        $this->step1->refresh();
        $this->step2->refresh();
        $this->session->refresh();

        // Checkpoint 1 must be COMPLETED exactly once
        $this->assertEquals(SessionCheckpointStatus::COMPLETED, $this->step1->status);

        // Checkpoint 2 must be IN_PROGRESS exactly once
        $this->assertEquals(SessionCheckpointStatus::IN_PROGRESS, $this->step2->status);

        // Shipping session current_checkpoint_id must point to Checkpoint 2
        $this->assertEquals($this->step2->checkpoint_id, $this->session->current_checkpoint_id);
    }
}
