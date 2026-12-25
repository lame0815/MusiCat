<?php
declare(strict_types=1);

/**
 * Tracks that are used in at least one production, most used first.
 * Warnings follow the production warnings: blocked track/license and disputed license.
 *
 * @return array<int,array{
 *   id:int, title:string, count:int,
 *   license_id:?int, license:string, licensor:string,
 *   productions:array<int,array{id:int,title:string}>,
 *   warnings:array<int,array{level:string,text:string}>
 * }>
 */
function license_report_rows(PDO $db): array
{
    $rows = $db->query(
        'SELECT t.id, t.title, t.filename, t.blocked, t.block_note, t.license_id,
                MAX(l.label) AS lic_label,
                MAX(l.validity_status) AS lic_status,
                MAX(o.name) AS licensor_name,
                COUNT(DISTINCT u.production_id) AS prod_count
         FROM production_usages u
         JOIN tracks t ON t.id = u.track_id
         LEFT JOIN licenses l ON l.id = t.license_id
         LEFT JOIN licensors o ON o.id = l.licensor_id
         GROUP BY t.id, t.title, t.filename, t.blocked, t.block_note, t.license_id
         ORDER BY prod_count DESC, COALESCE(NULLIF(t.title, \'\'), t.filename) ASC, t.id ASC'
    )->fetchAll(PDO::FETCH_ASSOC);

    $prods = [];
    $st = $db->query(
        'SELECT DISTINCT u.track_id, p.id, p.title
         FROM production_usages u
         JOIN productions p ON p.id = u.production_id
         WHERE u.track_id IS NOT NULL
         ORDER BY COALESCE(p.release_date, p.production_date) DESC, p.id DESC'
    );
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $prods[(int)$r['track_id']][] = ['id' => (int)$r['id'], 'title' => (string)$r['title']];
    }

    $out = [];
    foreach ($rows as $r) {
        $tid = (int)$r['id'];
        $w   = [];
        if ((int)$r['blocked'] === 1) {
            $w[] = ['level' => 'warn', 'text' => 'Track is blocked' . ($r['block_note'] ? ': ' . $r['block_note'] : '')];
        }
        if ($r['lic_status'] === 'blocked') {
            $w[] = ['level' => 'warn', 'text' => 'License is blocked'];
        }
        if ($r['lic_status'] === 'dispute') {
            $w[] = ['level' => 'warn', 'text' => 'License is disputed'];
        }
        $out[] = [
            'id'          => $tid,
            'title'       => (string)($r['title'] !== null && $r['title'] !== ''
                                ? $r['title']
                                : pathinfo((string)$r['filename'], PATHINFO_FILENAME)),
            'count'       => (int)$r['prod_count'],
            'license_id'  => $r['license_id'] !== null ? (int)$r['license_id'] : null,
            'license'     => (string)($r['lic_label'] ?? ''),
            'licensor'    => (string)($r['licensor_name'] ?? ''),
            'productions' => $prods[$tid] ?? [],
            'warnings'    => $w,
        ];
    }
    return $out;
}