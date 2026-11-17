<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Staff documents checklist: HR sets out the documents every staff member must have on file (ID, CV, FFC, contract,
 * induction, termination letter …). Each upload is a normal Document linked to the staff member, tagged with the
 * requirement it satisfies, so it keeps the version history, access log and archive/restore of every other document.
 *
 * Also: one profile picture per user (shown in the sidebar, staff directory, staff profile and business card).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_document_types', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('description', 255)->nullable();
            $table->string('applies_to', 20)->default('everyone'); // everyone | agents | office
            $table->string('stage', 20)->default('joining');       // joining | leaving (only once someone has left)
            $table->boolean('required')->default(true);
            $table->boolean('has_expiry')->default(false);
            $table->boolean('staff_can_upload')->default(true);
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->foreignId('staff_document_type_id')->nullable()->after('linked_model_id')->constrained('staff_document_types')->nullOnDelete();
            $table->date('expires_on')->nullable()->after('staff_document_type_id');
        });

        $now = now();
        DB::table('staff_document_types')->insert(array_map(fn ($r, $i) => [
            'name' => $r[0], 'description' => $r[1], 'applies_to' => $r[2], 'stage' => $r[3], 'has_expiry' => $r[4], 'staff_can_upload' => $r[5],
            'required' => true, 'position' => $i, 'created_at' => $now, 'updated_at' => $now,
        ], [
            ['ID document', 'Certified copy of the ID or passport', 'everyone', 'joining', false, true],
            ['CV', 'Latest CV', 'everyone', 'joining', false, true],
            ['FFC certificate', 'Current PPRA Fidelity Fund Certificate', 'agents', 'joining', true, true],
            ['Signed contract', 'Signed employment / independent contractor agreement', 'everyone', 'joining', false, false],
            ['Induction', 'Signed induction form', 'everyone', 'joining', false, true],
            ['Termination letter', 'Resignation or termination letter', 'everyone', 'leaving', false, false],
        ], array_keys(array_fill(0, 6, null))));

        Schema::table('users', function (Blueprint $table) {
            $table->string('photo_path')->nullable()->after('phone');
        });
        // Photos already uploaded on business cards become the person's profile picture.
        foreach (DB::table('agent_cards')->whereNotNull('photo_path')->get(['staff_id', 'photo_path']) as $c) {
            $userId = DB::table('staff')->where('id', $c->staff_id)->value('user_id');
            if ($userId) {
                DB::table('users')->where('id', $userId)->update(['photo_path' => $c->photo_path]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('photo_path'));
        Schema::table('documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('staff_document_type_id');
            $table->dropColumn('expires_on');
        });
        Schema::dropIfExists('staff_document_types');
    }
};
