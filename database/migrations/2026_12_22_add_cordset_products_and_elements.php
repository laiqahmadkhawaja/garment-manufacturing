<?php
/**
 * One-Time Migration: Seed 2pc Cordset & 3pc Cordset products and Cordset elements
 * Executed automatically by migrate.php / System Update Manager ONCE and tracked in `system_migrations`.
 */

if (!isset($db) || !($db instanceof PDO)) {
    throw new RuntimeException('Database handle ($db) is required to run migration.');
}

// 1. Ensure Cordset elements exist in garment_element_catalog
if (function_exists('sync_garment_element_catalog_items')) {
    sync_garment_element_catalog_items($db, [
        ['name' => 'Front',       'qty' => 1, 'ppp' => 1, 'rpp' => 20, 'sam' => 3.5, 'press_divisor' => 2.5, 'notes' => '1 panel = 1 front body'],
        ['name' => 'Back',        'qty' => 1, 'ppp' => 1, 'rpp' => 20, 'sam' => 3.5, 'press_divisor' => 2.5, 'notes' => '1 panel = 1 back body'],
        ['name' => 'Bazo',        'qty' => 2, 'ppp' => 2, 'rpp' => 20, 'sam' => 4.0, 'press_divisor' => 2.5, 'notes' => '1 panel yields 2 sleeves'],
        ['name' => 'Trouser',     'qty' => 1, 'ppp' => 1, 'rpp' => 20, 'sam' => 3.5, 'press_divisor' => 2.5, 'notes' => 'Cordset trouser / pajama panel'],
        ['name' => 'Upper Front', 'qty' => 1, 'ppp' => 1, 'rpp' => 20, 'sam' => 3.5, 'press_divisor' => 2.5, 'notes' => '3pc Cordset upper front panel'],
        ['name' => 'Upper Back',  'qty' => 1, 'ppp' => 1, 'rpp' => 20, 'sam' => 3.5, 'press_divisor' => 2.5, 'notes' => '3pc Cordset upper back panel'],
        ['name' => 'Upper Bazo',  'qty' => 2, 'ppp' => 2, 'rpp' => 20, 'sam' => 4.0, 'press_divisor' => 2.5, 'notes' => 'Optional upper sleeves for 3pc Cordset'],
    ]);
}

// Resolve Sweater workflow template as sensible default if available
$defaultWtId = $db->query("SELECT id FROM workflow_templates WHERE is_active = 1 AND (LOWER(name) LIKE '%cordset%' OR LOWER(product_type) LIKE '%cordset%' OR LOWER(product_type) = 'sweater') ORDER BY id ASC LIMIT 1")->fetchColumn();
$defaultWtId = $defaultWtId ? (int)$defaultWtId : null;

$seedProducts = [
    [
        'code'         => 'PRD-CORD-2PC',
        'name'         => '2pc Cordset',
        'product_type' => 'Cordset 2pc',
        'description'  => '2pc Cordset (Front, Back, Bazo, Trouser + Gala)',
        'elements'     => [
            ['Front',    1, 1, 1.0, 20, 3.5, 2.5, 'Main front panel'],
            ['Back',     1, 1, 1.0, 20, 3.5, 2.5, 'Main back panel'],
            ['Bazo',     2, 2, 1.0, 20, 4.0, 2.5, '1 panel yields 2 sleeves'],
            ['Trouser',  1, 1, 1.0, 20, 3.5, 2.5, 'Cordset trouser / pajama panel'],
            ['Gol Gala', 1, 1, 1.0, 10, 1.5, 1.0, 'Neck rib / collar'],
        ],
    ],
    [
        'code'         => 'PRD-CORD-3PC',
        'name'         => '3pc Cordset',
        'product_type' => 'Cordset 3pc',
        'description'  => '3pc Cordset (Front, Back, Bazo, Trouser, Upper Front, Upper Back, Upper Bazo + Gala)',
        'elements'     => [
            ['Front',       1, 1, 1.0, 20, 3.5, 2.5, 'Inner shirt front'],
            ['Back',        1, 1, 1.0, 20, 3.5, 2.5, 'Inner shirt back'],
            ['Bazo',        2, 2, 1.0, 20, 4.0, 2.5, 'Inner shirt sleeves (2 pcs / 1 palla)'],
            ['Trouser',     1, 1, 1.0, 20, 3.5, 2.5, 'Cordset trouser panel'],
            ['Upper Front', 1, 1, 1.0, 20, 3.5, 2.5, '3pc Upper front panel'],
            ['Upper Back',  1, 1, 1.0, 20, 3.5, 2.5, '3pc Upper back panel'],
            ['Upper Bazo',  2, 2, 1.0, 20, 4.0, 2.5, 'Optional upper sleeves (uncheck at lot if sleeveless upper)'],
            ['Gol Gala',    1, 1, 1.0, 10, 1.5, 1.0, 'Neck rib / collar'],
        ],
    ],
];

$findProd = $db->prepare("SELECT id FROM products WHERE LOWER(TRIM(code)) = LOWER(?) OR LOWER(TRIM(name)) = LOWER(?) LIMIT 1");
$insProd = $db->prepare("INSERT INTO products (code, name, product_type, description, default_workflow_template_id, is_active) VALUES (?, ?, ?, ?, ?, 1)");
$chkElem = $db->prepare("SELECT COUNT(*) FROM product_elements WHERE product_id = ?");
$insElem = $db->prepare("INSERT INTO product_elements (product_id, element_name, quantity, multiplier, pieces_per_palla, pallas_per_garment, rate_per_palla, default_sam_minutes, press_divisor, notes, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

$createdNames = [];
foreach ($seedProducts as $sp) {
    $findProd->execute([$sp['code'], $sp['name']]);
    $pId = (int)$findProd->fetchColumn();
    if ($pId <= 0) {
        $insProd->execute([$sp['code'], $sp['name'], $sp['product_type'], $sp['description'], $defaultWtId]);
        $pId = (int)$db->lastInsertId();
        $createdNames[] = $sp['name'];
    }
    $chkElem->execute([$pId]);
    if ((int)$chkElem->fetchColumn() === 0) {
        $sort = 1;
        foreach ($sp['elements'] as $el) {
            [$eName, $qty, $ppp, $ppg, $rpp, $sam, $div, $notes] = $el;
            $insElem->execute([$pId, $eName, $qty, $qty, $ppp, $ppg, $rpp, $sam, $div, $notes, $sort++]);
        }
    }
}

return 'Seeded Cordset products & catalog items' . (!empty($createdNames) ? ': ' . implode(', ', $createdNames) : ' (already present)');
