<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Unified schema v1.17 (17 December 2026), hand-written: the read-only view the website dashboard reads (X12), and the one story field
 * (the hardship text kept earlier is joined to the story). No table or column changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('website_stories')->whereNotNull('suffering')->where('suffering', '<>', '')->orderBy('id')->each(function ($row) {
            DB::table('website_stories')->where('id', $row->id)->update(['story' => trim(trim((string) $row->story)."\n\n".trim((string) $row->suffering)), 'suffering' => null]);
        });

        DB::statement('DROP VIEW IF EXISTS website_story_export');
        DB::statement(<<<'SQL'
CREATE VIEW website_story_export AS
SELECT s.project_id AS project_id, c.code AS city_code, p.project_number AS project_number, s.governorate AS governorate,
       p.name AS project_name_ar,
       o.first_name AS beneficiary_first_name_ar, o.father_name AS beneficiary_father_name_ar, o.last_name AS beneficiary_last_name_ar,
       SUBSTR(CAST(o.birth_date AS CHAR), 1, 4) AS birth_year, o.family_size AS family_members,
       g.name_ar AS category_ar, g.name_en AS category_en, d.name_ar AS donor_ar, d.name_en AS donor_en,
       st.name_en AS project_state,
       CASE WHEN st.name_en IN ('Financed', 'Finished', 'Canceled', 'Closed') THEN 1 ELSE 0 END AS is_funded,
       (SELECT MIN(l.taken_on) FROM loans l WHERE l.project_id = p.id AND l.deleted_at IS NULL) AS funded_on,
       s.story AS story_ar, s.skills AS skills_ar, s.latitude AS latitude, s.longitude AS longitude,
       s.sent_at AS sent_at, s.updated_at AS updated_at
FROM website_stories s
JOIN projects p ON p.id = s.project_id
JOIN cities c ON c.id = p.city_id
LEFT JOIN people o ON o.deleted_at IS NULL AND o.id = (
    SELECT a.person_id FROM project_applicants a WHERE a.project_id = p.id AND a.deleted_at IS NULL
    ORDER BY CASE WHEN a.role = 'مستفيد' THEN 0 ELSE 1 END, a.id LIMIT 1)
LEFT JOIN project_categories g ON g.id = p.project_category_id
LEFT JOIN donors d ON d.id = p.donor_id
LEFT JOIN project_states st ON st.id = (
    SELECT h.project_state_id FROM project_state_history h WHERE h.project_id = p.id AND h.is_current = 1 AND h.deleted_at IS NULL
    ORDER BY h.id DESC LIMIT 1)
WHERE s.status = 'sent' AND s.deleted_at IS NULL AND p.deleted_at IS NULL
SQL);
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS website_story_export');
    }
};
