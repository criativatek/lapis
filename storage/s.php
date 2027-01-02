<?php
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$u = App\Models\User::query()->where('email', 'admin@exemplo.test')->firstOrFail();
$o = $u->personalOrganization();
App\Models\PlatformSetting::current()->forceFill(['ai_enabled_features' => ['individual_results_analysis']])->save();
$s = App\Models\Organization::query()->whereNotNull('sandbox_of_user_id')->first() ?? $o->replicate(['ulid']);
$s->forceFill(['sandbox_of_user_id' => $u->id])->save();
$s->members()->syncWithoutDetaching([$u->id => ['joined_at' => now()]]);
echo 'user ', $u->id, ' org ', $o->id, "\n";
