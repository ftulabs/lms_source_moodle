<?php
/**
 * Detect Jobe cluster capacity for auto-scaling regrade workers.
 * Reads node count from /var/run/jobe_node_count (updated by cron every 30s).
 */
function get_jobe_node_count() {
    $file = '/var/run/jobe_node_count';
    if (file_exists($file)) {
        $count = (int)trim(file_get_contents($file));
        if ($count > 0) return $count;
    }
    return 4; // fallback
}

function get_available_ram_mb() {
    $meminfo = @file_get_contents('/proc/meminfo');
    if ($meminfo && preg_match('/MemAvailable:\s+(\d+)/', $meminfo, $m)) {
        return (int)($m[1] / 1024);
    }
    return 2048;
}

$jobe_nodes = get_jobe_node_count();
$available_ram = get_available_ram_mb();
$worker_ram = 80;
$max_by_ram = max(1, (int)(($available_ram - 500) / $worker_ram));
$ideal_by_jobe = $jobe_nodes * 5;
$recommended = min($max_by_ram, $ideal_by_jobe, 50);
$recommended = max(4, $recommended);

echo json_encode([
    'jobe_nodes' => $jobe_nodes,
    'available_ram_mb' => $available_ram,
    'max_by_ram' => $max_by_ram,
    'ideal_by_jobe' => $ideal_by_jobe,
    'recommended_workers' => $recommended,
]);
