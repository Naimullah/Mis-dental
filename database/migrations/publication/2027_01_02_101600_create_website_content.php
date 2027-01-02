<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['clinic_websites', 'website_supported_locales', 'website_pages', 'website_posts',
        'website_media', 'website_page_translations', 'website_post_translations', 'website_media_translations'];

    public function up(): void
    {
        $id = DB::getDriverName() === 'sqlite' ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
        DB::statement("CREATE TABLE clinic_websites (
            id $id, clinic_id BIGINT NOT NULL REFERENCES clinics(id), branch_id BIGINT,
            primary_domain VARCHAR(180) NOT NULL CHECK (length(trim(primary_domain)) BETWEEN 1 AND 180),
            subdomain VARCHAR(180) NOT NULL CHECK (length(trim(subdomain)) BETWEEN 1 AND 180),
            theme_code VARCHAR(40) NOT NULL, status VARCHAR(40) NOT NULL DEFAULT 'draft' CHECK(status IN ('draft','published','withdrawn')),
            published_at TIMESTAMPTZ, created_at TIMESTAMPTZ NOT NULL,
            default_locale_code VARCHAR(20) REFERENCES locales(code), localized_url_strategy VARCHAR(24),
            CHECK (status<>'published' OR (published_at IS NOT NULL AND default_locale_code IS NOT NULL)),
            UNIQUE(clinic_id,id), FOREIGN KEY(clinic_id,branch_id) REFERENCES clinic_branches(clinic_id,id)
        )");
        DB::statement('CREATE UNIQUE INDEX website_domain ON clinic_websites(lower(primary_domain))');
        DB::statement('CREATE UNIQUE INDEX website_subdomain ON clinic_websites(lower(subdomain))');
        DB::statement('CREATE TABLE website_supported_locales (
            clinic_id BIGINT NOT NULL, website_id BIGINT NOT NULL, locale_code VARCHAR(20) NOT NULL REFERENCES locales(code),
            is_published BOOLEAN NOT NULL DEFAULT FALSE, is_default BOOLEAN NOT NULL DEFAULT FALSE,
            PRIMARY KEY(website_id,locale_code), FOREIGN KEY(clinic_id,website_id) REFERENCES clinic_websites(clinic_id,id)
        )');
        DB::statement('CREATE UNIQUE INDEX website_default_locale ON website_supported_locales(website_id) WHERE is_default');
        foreach (['page', 'post', 'media'] as $kind) {
            $table = $kind === 'media' ? 'website_media' : "website_{$kind}s";
            $fields = match ($kind) {
                'page' => 'page_type VARCHAR(40) NOT NULL, sort_order BIGINT NOT NULL DEFAULT 0,',
                'post' => 'published_at TIMESTAMPTZ,',
                'media' => 'media_type VARCHAR(40) NOT NULL, storage_key VARCHAR(500) NOT NULL UNIQUE, alt_text TEXT NOT NULL,',
            };
            $state = $kind === 'media' ? 'publication_status' : 'status';
            $slug = $kind === 'media' ? '' : 'slug VARCHAR(180) NOT NULL CHECK(length(trim(slug)) BETWEEN 1 AND 180),';
            DB::statement("CREATE TABLE $table (
                id $id, clinic_id BIGINT NOT NULL, website_id BIGINT NOT NULL,
                $fields $slug $state VARCHAR(40) NOT NULL DEFAULT 'draft' CHECK($state IN ('draft','published','withdrawn')),
                created_at TIMESTAMPTZ NOT NULL, UNIQUE(clinic_id,website_id,id),
                FOREIGN KEY(clinic_id,website_id) REFERENCES clinic_websites(clinic_id,id)
            )");
            if ($kind !== 'media') {
                DB::statement("CREATE UNIQUE INDEX {$table}_slug ON $table(website_id,lower(slug))");
            }

            $translated = $kind === 'media' ? 'alt_text VARCHAR(220) NOT NULL, caption_text VARCHAR(240),'
                : 'title VARCHAR(180) NOT NULL, body_html TEXT NOT NULL,'.($kind === 'page' ? ' seo_description TEXT NOT NULL,' : '');
            DB::statement("CREATE TABLE website_{$kind}_translations (
                clinic_id BIGINT NOT NULL, website_id BIGINT NOT NULL, {$kind}_id BIGINT NOT NULL, locale_code VARCHAR(20) NOT NULL,
                $translated PRIMARY KEY({$kind}_id,locale_code),
                FOREIGN KEY(clinic_id,website_id,{$kind}_id) REFERENCES $table(clinic_id,website_id,id),
                FOREIGN KEY(website_id,locale_code) REFERENCES website_supported_locales(website_id,locale_code)
            )");
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (DB::table($table)->exists()) {
                throw new LogicException('Preserve website content.');
            }
        }
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::drop($table);
        }
    }
};
