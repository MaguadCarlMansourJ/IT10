<?php
header("Content-Type: application/json");
require "db.php";

$data = json_decode(file_get_contents("php://input"), true);

// Auto-sync physical LOCKED state when ESP32 boots or restarts
if (($data["action"] ?? "") === "sync_boot") {
    $conn->query("UPDATE compartments SET is_open = 0");
    echo json_encode(["ok" => true, "msg" => "All compartments synced to LOCKED"]);
    exit;
}

$uid = strtoupper(trim($data["uid"] ?? ""));
$is_open = !empty($data["is_open"]) ? 1 : 0;

$stmt = $conn->prepare("SELECT * FROM compartments WHERE tag_uid = ?");
$stmt->bind_param("s", $uid);
$stmt->execute();
$box = $stmt->get_result()->fetch_assoc();

if (!$box) {
    echo json_encode(["ok" => false, "lcd1" => "ACCESS DENIED", "lcd2" => "Unknown Tag"]);
    exit;
}

$box_id = $box["box_id"];
$status = $box["status"];
$item_name = $box["item_name"];
$claimant = $box["claimant_name"];
$lcd1 = "BOX $box_id: " . ($is_open ? "OPEN" : "LOCKED");
$lcd2 = $status;

function addLog($conn, $box_id, $action, $details) {
    $log = $conn->prepare("INSERT INTO logs (box_id, action, details) VALUES (?, ?, ?)");
    $log->bind_param("sss", $box_id, $action, $details);
    $log->execute();
}

if ($is_open === 1) {
    if ($status === "PENDING_DEPOSIT") {
        $lcd2 = "PLACE ITEM IN";
        addLog($conn, $box_id, "UNLOCK_DEPOSIT", "Box $box_id unlocked to deposit '$item_name'");
    } elseif ($status === "PENDING_CLAIM") {
        $lcd2 = "TAKE YOUR ITEM";
        addLog($conn, $box_id, "UNLOCK_CLAIM", "Box $box_id unlocked for $claimant to claim '$item_name'");
    } else {
        addLog($conn, $box_id, "UNLOCKED", "Box $box_id unlocked via RFID tap");
    }
} else {
    if ($status === "PENDING_DEPOSIT") {
        $status = "OCCUPIED";
        $lcd2 = "ITEM STORED!";
        addLog($conn, $box_id, "DEPOSITED", "'$item_name' secured inside Box $box_id");
    } elseif ($status === "PENDING_CLAIM") {
        addLog($conn, $box_id, "CLAIMED", "'$item_name' officially claimed by $claimant");
        $reset = $conn->prepare("UPDATE compartments SET status='AVAILABLE', item_name='', category='', item_description='', found_location='', found_datetime=NULL, finder_name='', finder_contact='', date_registered=NULL, claimant_name='', claimant_id='', is_open=0 WHERE box_id=?");
        $reset->bind_param("s", $box_id);
        $reset->execute();
        echo json_encode(["ok" => true, "lcd1" => substr($lcd1, 0, 16), "lcd2" => "CLAIM COMPLETE"]);
        exit;
    } else {
        addLog($conn, $box_id, "LOCKED", "Box $box_id locked via RFID tap");
    }
}

$upd = $conn->prepare("UPDATE compartments SET status=?, is_open=? WHERE box_id=?");
$upd->bind_param("sis", $status, $is_open, $box_id);
$upd->execute();

echo json_encode([
    "ok" => true,
    "lcd1" => substr($lcd1, 0, 16),
    "lcd2" => substr($lcd2, 0, 16)
]);
?>