<?php

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_host')->default(false)->after('password');
        });

        Schema::create('workspaces', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug', 80)->unique();
            $table->timestamps();
        });

        Schema::create('workspace_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 16)->default('member');
            $table->timestamps();
            $table->unique(['workspace_id', 'user_id']);
        });

        Schema::table('league_profiles', function (Blueprint $table) {
            $table->dropUnique(['profile_id']);
            $table->foreignId('workspace_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
        });

        Schema::table('auction_states', function (Blueprint $table) {
            $table->dropUnique(['profile_id']);
            $table->foreignId('workspace_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
        });

        Schema::table('advisor_activities', function (Blueprint $table) {
            $table->foreignId('workspace_id')->nullable()->after('id')->constrained()->nullOnDelete();
        });

        $host = User::query()->orderBy('id')->first();
        if ($host) {
            $host->forceFill(['is_host' => true])->save();
            $workspace = Workspace::query()->create([
                'name' => 'La nostra sala',
                'slug' => 'la-nostra-sala',
            ]);
            User::query()->each(function (User $user) use ($workspace, $host) {
                $workspace->members()->attach($user->id, [
                    'role' => $user->is($host) ? 'owner' : 'member',
                ]);
            });
            DB::table('league_profiles')->update(['workspace_id' => $workspace->id]);
            DB::table('auction_states')->update(['workspace_id' => $workspace->id]);
            DB::table('advisor_activities')->update(['workspace_id' => $workspace->id]);
            $this->moveDirectory(base_path('data/processed'), $workspace->id, ['sala-']);
            $this->moveDirectory(base_path('data/uploads'), $workspace->id, ['sala-']);
        }

        Schema::table('league_profiles', function (Blueprint $table) {
            $table->unique(['workspace_id', 'profile_id']);
        });
        Schema::table('auction_states', function (Blueprint $table) {
            $table->unique(['workspace_id', 'profile_id']);
        });
    }

    /**
     * @param  list<string>  $skipPrefixes
     */
    private function moveDirectory(string $root, int $workspaceId, array $skipPrefixes): void
    {
        if (! is_dir($root)) {
            return;
        }
        $target = $root.'/sala-'.$workspaceId;
        if (! is_dir($target) && ! mkdir($target, 0775, true) && ! is_dir($target)) {
            return;
        }
        foreach (scandir($root) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.') || $entry === 'sala-'.$workspaceId) {
                continue;
            }
            foreach ($skipPrefixes as $prefix) {
                if (str_starts_with($entry, $prefix)) {
                    continue 2;
                }
            }
            $from = $root.'/'.$entry;
            $to = $target.'/'.$entry;
            if (! file_exists($to)) {
                rename($from, $to);
            }
        }
    }

    public function down(): void
    {
        Schema::table('advisor_activities', function (Blueprint $table) {
            $table->dropConstrainedForeignId('workspace_id');
        });
        Schema::table('auction_states', function (Blueprint $table) {
            $table->dropUnique(['workspace_id', 'profile_id']);
            $table->dropConstrainedForeignId('workspace_id');
            $table->unique('profile_id');
        });
        Schema::table('league_profiles', function (Blueprint $table) {
            $table->dropUnique(['workspace_id', 'profile_id']);
            $table->dropConstrainedForeignId('workspace_id');
            $table->unique('profile_id');
        });
        Schema::dropIfExists('workspace_user');
        Schema::dropIfExists('workspaces');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_host');
        });
    }
};
