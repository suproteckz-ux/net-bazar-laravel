<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Clears the concatenated/broken seo_description from manual category ID 1
// ("Кресла с подголовником"). The live description contains "купиКупить" and
// "онлайн.ть | NetBazar" — word fragments caused by an adjacent-string splice
// bug in an earlier generation run. The admin-generated AI draft (draft_meta_description)
// is intact and can be published via the UI to restore a correct description.
//
// Clearing the live field (setting to NULL) makes the public page fall back to
// the generated default until the draft is published — this is safer than leaving
// corrupted text visible to search engines (D15/NB-SEO-09).
return new class extends Migration
{
    public function up(): void
    {
        if (!DB::getSchemaBuilder()->hasTable('manual_categories')) {
            return;
        }

        // Only clear if the specific broken pattern is still present — idempotent.
        $cat = DB::table('manual_categories')->where('id', 1)->first();
        if (!$cat) return;

        $desc = (string) ($cat->seo_description ?? '');
        $hasBrokenPattern = str_contains($desc, 'купиКупить')
            || str_contains($desc, 'онлайн.ть')
            || str_contains($desc, 'NetBazar.')   // "NetBazar.ть"
            || (mb_strlen($desc) > 10 && preg_match('/[а-яёА-ЯЁ][А-ЯЁ]/u', $desc)); // CamelCase in Cyrillic

        if ($hasBrokenPattern) {
            DB::table('manual_categories')->where('id', 1)->update([
                'seo_description' => null,
                'updated_at'      => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Cannot restore the corrupted value — this migration is intentionally irreversible.
    }
};
