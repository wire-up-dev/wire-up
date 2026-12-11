<?php

declare(strict_types=1);

use App\Services\PageCache;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $homePageId = json_decode((string) DB::table('settings')->where('key', 'home_page_id')->value('value'));

        $welcomeId = DB::table('pages')
            ->where('id', is_int($homePageId) ? $homePageId : 0)
            ->whereColumn('updated_at', 'created_at')
            ->whereExists(fn (Builder $query): Builder => $query->from('slugs')
                ->whereColumn('slugs.sluggable_id', 'pages.id')
                ->where('slugs.sluggable_type', 'page')
                ->where('slugs.slug', 'welcome'))
            ->whereNotExists(fn (Builder $query): Builder => $query->from('revisions')
                ->whereColumn('revisions.revisionable_id', 'pages.id')
                ->where('revisions.revisionable_type', 'page'))
            ->value('id');

        if ($welcomeId === null) {
            return;
        }

        DB::table('blocks')->where('blockable_type', 'page')->where('blockable_id', $welcomeId)->delete();
        DB::table('translations')->where('translatable_type', 'page')->where('translatable_id', $welcomeId)->delete();
        DB::table('slugs')->where('sluggable_type', 'page')->where('sluggable_id', $welcomeId)->delete();
        DB::table('pages')->where('id', $welcomeId)->delete();

        $homeId = DB::table('slugs')->where('sluggable_type', 'page')->where('slug', 'home')->orderBy('sluggable_id')->value('sluggable_id');

        DB::table('settings')->where('key', 'home_page_id')->update(['value' => json_encode($homeId), 'updated_at' => now()]);

        cache()->forget('site-config');
        resolve(PageCache::class)->flush();
    }
};
