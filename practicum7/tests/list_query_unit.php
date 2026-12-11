<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require dirname(__DIR__) . '/list_query.php';
function verify(bool $ok, string $what): void { if (!$ok) { throw new RuntimeException($what); } echo "PASS: $what\n"; }
$o = listOptions(['q'=>' Вис ', 'limit'=>'050']);
[$sql,$params] = listQuery($o);
verify($params === ['q'=>'%Вис%'] && str_contains($sql,'t.priority LIKE :q') && str_ends_with($sql,' LIMIT 50'), 'normalized LIKE and numeric limit');
[$old,$oldParams] = listQuery($o,false);
verify($oldParams === $params && !str_contains($old,'GROUP BY') && str_ends_with($old,' LIMIT 50'), 'N+1 uses identical filtering');
$o = listOptions(['priority'=>'Високий','due_from'=>'2026-12-01','due_to'=>'2026-12-07']);
[$sql,$params] = listQuery($o,true,true);
verify(substr_count($sql,'IGNORE INDEX') === 2 && str_contains($sql,'t.priority = :priority') && str_contains($sql,'t.due_date >= :due_from') && str_contains($sql,'t.due_date <= :due_to') && count($params) === 3, 'exact date range and index comparison');
foreach ([['q'=>[]],['priority'=>'invalid'],['limit'=>'1 OR 1=1'],['limit'=>'0'],['due_from'=>'2026-02-30'],['due_from'=>'2026-12-07','due_to'=>'2026-12-01']] as $invalid) {
    try { listOptions($invalid); throw new RuntimeException('Invalid input accepted'); } catch (InvalidArgumentException $e) {}
}
verify(true,'invalid filters rejected');
