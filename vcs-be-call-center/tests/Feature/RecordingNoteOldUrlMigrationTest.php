<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Finding N8: migration thêm cột recording_note_old_url (link cũ còn nằm trong Private Note).
 */
final class RecordingNoteOldUrlMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const COLUMN = 'recording_note_old_url';

    private function migration(): object
    {
        return require base_path('database/migrations/2026_12_11_000001_add_recording_note_old_url_to_call_ticket_associations.php');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Schema::dropIfExists('call_ticket_associations');
        Schema::create('call_ticket_associations', function (Blueprint $t): void {
            $t->id();
            $t->string('call_uniqueid', 64);
            $t->string('recording_url')->nullable();
        });
        DB::table('call_ticket_associations')->insert(['call_uniqueid' => 'a.1', 'recording_url' => 'https://x/recording-a_1.ogg']);
    }

    #[Test]
    public function up_adds_a_nullable_column_and_keeps_existing_rows(): void
    {
        $this->migration()->up();

        $this->assertTrue(Schema::hasColumn('call_ticket_associations', self::COLUMN));
        $row = DB::table('call_ticket_associations')->first();
        $this->assertNull($row->{self::COLUMN});
        $this->assertSame('https://x/recording-a_1.ogg', $row->recording_url);
    }

    #[Test]
    public function up_can_run_twice(): void
    {
        $this->migration()->up();
        $this->migration()->up();

        $this->assertTrue(Schema::hasColumn('call_ticket_associations', self::COLUMN));
    }

    #[Test]
    public function down_removes_the_column(): void
    {
        $this->migration()->up();
        $this->migration()->down();

        $this->assertFalse(Schema::hasColumn('call_ticket_associations', self::COLUMN));
    }

    #[Test]
    public function up_does_nothing_when_the_table_does_not_exist(): void
    {
        Schema::drop('call_ticket_associations');

        $this->migration()->up();

        $this->assertFalse(Schema::hasTable('call_ticket_associations'));
    }
}
