<?php
require "db.php";

function addLog($conn, $box_id, $action, $details) {
    $log = $conn->prepare("INSERT INTO logs (box_id, action, details) VALUES (?, ?, ?)");
    $log->bind_param("sss", $box_id, $action, $details);
    $log->execute();
}

// Handle Form Actions
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $action = $_POST["action"] ?? "";
    $box_id = $_POST["box_id"] ?? "";

    if ($action === "register") {
        $item = trim($_POST["item_name"]);
        $cat = trim($_POST["category"]);
        $desc = trim($_POST["item_description"]);
        $loc = trim($_POST["found_location"]);
        $found_dt = str_replace("T", " ", $_POST["found_datetime"]);
        $finder = trim($_POST["finder_name"]);
        $contact = trim($_POST["finder_contact"]);

        $stmt = $conn->prepare("UPDATE compartments SET status='PENDING_DEPOSIT', item_name=?, category=?, item_description=?, found_location=?, found_datetime=?, finder_name=?, finder_contact=?, date_registered=NOW(), claimant_name='', claimant_id='' WHERE box_id=?");
        $stmt->bind_param("ssssssss", $item, $cat, $desc, $loc, $found_dt, $finder, $contact, $box_id);
        $stmt->execute();

        addLog($conn, $box_id, "REGISTERED", "Registered '$item' ($cat) found at $loc by $finder");
    } 
    elseif ($action === "claim") {
        $claimant = trim($_POST["claimant_name"]);
        $claimant_id = trim($_POST["claimant_id"]);
        $stmt = $conn->prepare("UPDATE compartments SET status='PENDING_CLAIM', claimant_name=?, claimant_id=? WHERE box_id=?");
        $stmt->bind_param("sss", $claimant, $claimant_id, $box_id);
        $stmt->execute();

        addLog($conn, $box_id, "CLAIM_APPROVED", "Claim authorized for $claimant (ID: $claimant_id)");
    }
    elseif ($action === "force_reset") {
        $stmt = $conn->prepare("UPDATE compartments SET status='AVAILABLE', item_name='', category='', item_description='', found_location='', found_datetime=NULL, finder_name='', finder_contact='', date_registered=NULL, claimant_name='', claimant_id='', is_open=0 WHERE box_id=?");
        $stmt->bind_param("s", $box_id);
        $stmt->execute();

        addLog($conn, $box_id, "DISPOSED_RESET", "Unclaimed/expired item cleared & Box $box_id reset to AVAILABLE");
    }
    elseif ($action === "simulate_aging") {
        $years = intval($_POST["years"] ?? 1);
        $days = $years * 366;
        $stmt = $conn->prepare("UPDATE compartments SET date_registered = DATE_SUB(NOW(), INTERVAL ? DAY) WHERE box_id=? AND date_registered IS NOT NULL");
        $stmt->bind_param("is", $days, $box_id);
        $stmt->execute();

        addLog($conn, $box_id, "AGING_SIMULATED", "Simulated +{$years} year(s) storage aging on Box $box_id for demo");
    }

    header("Location: index.php");
    exit;
}

$boxes = $conn->query("SELECT *, DATEDIFF(NOW(), date_registered) AS days_stored FROM compartments ORDER BY box_id")->fetch_all(MYSQLI_ASSOC);
$logs = $conn->query("SELECT * FROM logs ORDER BY id DESC LIMIT 20")->fetch_all(MYSQLI_ASSOC);

// Compute KPI Metrics & Overdue Alerts
$totalBoxes = count($boxes);
$availableCount = 0;
$occupiedCount = 0;
$pendingCount = 0;
$overdueCount = 0;
$alerts = [];

foreach ($boxes as &$b) {
    $days = intval($b["days_stored"] ?? 0);
    $b["aging_level"] = "NORMAL";

    if ($b["status"] === "AVAILABLE") $availableCount++;
    if ($b["status"] === "OCCUPIED") $occupiedCount++;
    if ($b["status"] === "PENDING_DEPOSIT" || $b["status"] === "PENDING_CLAIM") $pendingCount++;

    if (!empty($b["date_registered"]) && $b["status"] !== "AVAILABLE") {
        if ($days >= 730) {
            $b["aging_level"] = "OVERDUE_2YR";
            $overdueCount++;
            $alerts[] = "CRITICAL (2+ Years Unclaimed): '{$b['item_name']}' in Box {$b['box_id']} has been stored for {$days} days (since {$b['date_registered']}). Ready for disposal/donation!";
        } elseif ($days >= 365) {
            $b["aging_level"] = "OVERDUE_1YR";
            $overdueCount++;
            $alerts[] = "WARNING (1+ Year Unclaimed): '{$b['item_name']}' in Box {$b['box_id']} has been stored for {$days} days (since {$b['date_registered']}). Please review or notify administration.";
        }
    }
}
unset($b);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Smart Lost & Found Locker Management System</title>
  <link rel="stylesheet" href="style.css">
</head>
<body>

<div class="topbar">
  <h1>Smart Lost & Found Locker Management System</h1>
  <div class="topbar-right">
    <span>Auto-Sync: <strong id="syncStatus">Live</strong></span>
    <button class="btn-primary" onclick="openRegisterModal('A')">+ Register Found Item</button>
  </div>
</div>

<div class="container">

  <!-- 1-2 Year Overdue Storage Notifications -->
  <?php foreach ($alerts as $alert): ?>
    <div class="alert-banner <?= strpos($alert, 'WARNING') !== false ? 'warn' : '' ?>">
      <span><strong>STORAGE RETENTION NOTICE:</strong> <?= htmlspecialchars($alert) ?></span>
    </div>
  <?php endforeach; ?>

  <!-- Clickable KPI Cards -->
  <div class="kpi-grid">
    <div class="kpi-card active" onclick="filterTable('ALL', this)">
      <div class="kpi-title">Total Lockers</div>
      <div class="kpi-value"><?= $totalBoxes ?></div>
      <div class="kpi-sub">Click to show all</div>
    </div>
    <div class="kpi-card" onclick="filterTable('AVAILABLE', this)">
      <div class="kpi-title">Available</div>
      <div class="kpi-value" style="color: var(--success);"><?= $availableCount ?></div>
      <div class="kpi-sub">Ready for deposit</div>
    </div>
    <div class="kpi-card" onclick="filterTable('OCCUPIED', this)">
      <div class="kpi-title">Occupied</div>
      <div class="kpi-value" style="color: var(--danger);"><?= $occupiedCount ?></div>
      <div class="kpi-sub">Items secured inside</div>
    </div>
    <div class="kpi-card" onclick="filterTable('PENDING', this)">
      <div class="kpi-title">Pending RFID Tap</div>
      <div class="kpi-value" style="color: var(--primary);"><?= $pendingCount ?></div>
      <div class="kpi-sub">Awaiting deposit/claim</div>
    </div>
    <div class="kpi-card" onclick="filterTable('OVERDUE', this)">
      <div class="kpi-title">Unclaimed (1–2+ Yrs)</div>
      <div class="kpi-value" style="color: var(--warning);"><?= $overdueCount ?></div>
      <div class="kpi-sub">Retention alert active</div>
    </div>
  </div>

  <!-- Live Hardware Compartment Cards -->
  <div class="locker-grid">
    <?php foreach ($boxes as $b): ?>
      <div class="locker-card <?= $b['status'] ?>">
        <div class="locker-header">
          <h2>Compartment <?= htmlspecialchars($b['box_id']) ?> <small style="color:#64748b; font-weight:normal;">(RFID: <?= htmlspecialchars($b['tag_uid']) ?>)</small></h2>
          <div>
            <span class="badge <?= $b['status'] ?>"><?= str_replace('_', ' ', $b['status']) ?></span>
            <?php if ($b['aging_level'] === 'OVERDUE_1YR'): ?>
              <span class="badge OVERDUE_1YR">1+ YR STORED</span>
            <?php elseif ($b['aging_level'] === 'OVERDUE_2YR'): ?>
              <span class="badge OVERDUE_2YR">2+ YRS OVERDUE</span>
            <?php endif; ?>
          </div>
        </div>
        <p class="locker-detail"><strong>Door State:</strong> <?= $b['is_open'] ? '<span style="color:#dc2626;font-weight:bold;">UNLOCKED (OPEN)</span>' : '<span style="color:#059669;font-weight:bold;">LOCKED</span>' ?></p>
        <p class="locker-detail"><strong>Stored Item:</strong> <?= htmlspecialchars($b['item_name'] ?: 'Empty Compartment') ?> <?= $b['category'] ? '(' . htmlspecialchars($b['category']) . ')' : '' ?></p>
        <p class="locker-detail"><strong>Found At:</strong> <?= htmlspecialchars($b['found_location'] ?: '-') ?> <?= $b['found_datetime'] ? 'on ' . htmlspecialchars($b['found_datetime']) : '' ?></p>
        <p class="locker-detail"><strong>Date Registered (Auto):</strong> <?= htmlspecialchars($b['date_registered'] ?: '-') ?> <?= !empty($b['date_registered']) ? "({$b['days_stored']} days ago)" : '' ?></p>
      </div>
    <?php endforeach; ?>
  </div>

  <!-- Interactive Compartment & Item Inventory Table -->
  <div class="section-card">
    <div class="section-header">
      <h3>Locker Inventory & Retention Tracker <span id="filterLabel" style="font-size:13px; color:#2563eb; font-weight:normal;">(Showing: ALL)</span></h3>
      <button class="btn-sm btn-view" onclick="location.reload()">Refresh Now</button>
    </div>
    <table id="inventoryTable">
      <thead>
        <tr>
          <th>Box</th>
          <th>Status & Retention</th>
          <th>Item Details</th>
          <th>Where & When Found</th>
          <th>Date Registered (Auto)</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($boxes as $b): 
          $rowFilterTags = $b['status'];
          if (strpos($b['status'], 'PENDING') !== false) $rowFilterTags .= ' PENDING';
          if ($b['aging_level'] !== 'NORMAL') $rowFilterTags .= ' OVERDUE';
        ?>
        <tr data-tags="<?= $rowFilterTags ?>">
          <td><strong>Box <?= htmlspecialchars($b['box_id']) ?></strong><br><small style="color:#64748b;"><?= htmlspecialchars($b['tag_uid']) ?></small></td>
          <td>
            <span class="badge <?= $b['status'] ?>"><?= str_replace('_', ' ', $b['status']) ?></span><br>
            <?php if ($b['aging_level'] === 'OVERDUE_1YR'): ?>
              <span class="badge OVERDUE_1YR" style="display:inline-block;margin-top:4px;">Notify: 1+ Yr Unclaimed</span>
            <?php elseif ($b['aging_level'] === 'OVERDUE_2YR'): ?>
              <span class="badge OVERDUE_2YR" style="display:inline-block;margin-top:4px;">Action: 2+ Yrs Expired</span>
            <?php endif; ?>
          </td>
          <td>
            <?php if ($b['item_name']): ?>
              <strong><?= htmlspecialchars($b['item_name']) ?></strong> <small>(<?= htmlspecialchars($b['category']) ?>)</small><br>
              <small style="color:#475569;"><?= htmlspecialchars($b['item_description']) ?></small>
            <?php else: ?>
              <span style="color:#94a3b8;">No item stored</span>
            <?php endif; ?>
          </td>
          <td>
            <?php if ($b['found_location']): ?>
              <strong><?= htmlspecialchars($b['found_location']) ?></strong><br>
              <small style="color:#64748b;"><?= htmlspecialchars($b['found_datetime']) ?></small>
            <?php else: ?>
              -
            <?php endif; ?>
          </td>
          <td>
            <?php if ($b['date_registered']): ?>
              <?= htmlspecialchars($b['date_registered']) ?><br>
              <small style="color:#64748b;">Stored: <strong><?= intval($b['days_stored']) ?> day(s)</strong></small>
            <?php else: ?>
              -
            <?php endif; ?>
          </td>
          <td>
            <div class="actions">
              <?php if ($b['status'] === 'AVAILABLE'): ?>
                <button class="btn-sm btn-register" onclick="openRegisterModal('<?= $b['box_id'] ?>')">+ Register Item</button>
              <?php else: ?>
                <button class="btn-sm btn-view" onclick='openDetailsModal(<?= json_encode($b) ?>)'>View</button>
                <button class="btn-sm btn-claim" onclick="openClaimModal('<?= $b['box_id'] ?>', '<?= htmlspecialchars($b['item_name'], ENT_QUOTES) ?>')">Authorize Claim</button>
                
                <form method="POST" style="display:inline;">
                  <input type="hidden" name="action" value="simulate_aging">
                  <input type="hidden" name="box_id" value="<?= $b['box_id'] ?>">
                  <input type="hidden" name="years" value="1">
                  <button type="submit" class="btn-sm btn-warn" title="Test 1-Year Overdue Notification">+1 Yr</button>
                </form>
                <form method="POST" style="display:inline;">
                  <input type="hidden" name="action" value="simulate_aging">
                  <input type="hidden" name="box_id" value="<?= $b['box_id'] ?>">
                  <input type="hidden" name="years" value="2">
                  <button type="submit" class="btn-sm btn-warn" title="Test 2-Year Overdue Notification">+2 Yrs</button>
                </form>

                <form method="POST" style="display:inline;" onsubmit="return confirm('Clear item and reset Box <?= $b['box_id'] ?> to AVAILABLE?');">
                  <input type="hidden" name="action" value="force_reset">
                  <input type="hidden" name="box_id" value="<?= $b['box_id'] ?>">
                  <button type="submit" class="btn-sm btn-danger">Reset</button>
                </form>
              <?php endif; ?>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <!-- Audit & RFID Scan History Table -->
  <div class="section-card">
    <div class="section-header">
      <h3>Real-Time Audit & RFID Activity Logs</h3>
    </div>
    <table>
      <thead>
        <tr><th>Timestamp</th><th>Box</th><th>Event Action</th><th>Details</th></tr>
      </thead>
      <tbody>
        <?php foreach ($logs as $l): ?>
          <tr>
            <td><?= htmlspecialchars($l['timestamp']) ?></td>
            <td><strong>Box <?= htmlspecialchars($l['box_id']) ?></strong></td>
            <td><span class="badge AVAILABLE"><?= htmlspecialchars($l['action']) ?></span></td>
            <td><?= htmlspecialchars($l['details']) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

</div>

<!-- MODAL 1: REGISTER FOUND ITEM -->
<div class="modal" id="registerModal">
  <div class="modal-content">
    <div class="modal-header">
      <h3>Register Found Item</h3>
      <button class="close-btn" onclick="closeModals()">&times;</button>
    </div>
    <form method="POST">
      <input type="hidden" name="action" value="register">
      <div class="form-row">
        <div class="form-group">
          <label>Assign Locker Compartment</label>
          <select name="box_id" id="regBoxSelect">
            <option value="A">Compartment A (Tag A)</option>
            <option value="B">Compartment B (Tag B)</option>
          </select>
        </div>
        <div class="form-group">
          <label>Item Category</label>
          <select name="category" required>
            <option value="Electronics / Gadget">Electronics / Gadget</option>
            <option value="Wallet / ID / Cards">Wallet / ID / Cards</option>
            <option value="Keys / Access Tag">Keys / Access Tag</option>
            <option value="Bag / Tumbler / Personal">Bag / Tumbler / Personal</option>
            <option value="Documents / Books">Documents / Books</option>
            <option value="Other">Other</option>
          </select>
        </div>
      </div>

      <div class="form-group">
        <label>Item Name *</label>
        <input type="text" name="item_name" placeholder="e.g., Black Leather Wallet / iPhone 13" required>
      </div>

      <div class="form-group">
        <label>Detailed Description (Color, Brand, Distinguishing Marks) *</label>
        <textarea name="item_description" rows="2" placeholder="e.g., Has a blue keychain and student ID inside" required></textarea>
      </div>

      <div class="form-row">
        <div class="form-group">
          <label>Where Was It Found? *</label>
          <input type="text" name="found_location" placeholder="e.g., Library 2nd Floor, Table 4" required>
        </div>
        <div class="form-group">
          <label>Date & Time Found *</label>
          <input type="datetime-local" name="found_datetime" id="foundDateTimeInput" required>
        </div>
      </div>

      <div class="form-row">
        <div class="form-group">
          <label>Finder's Full Name *</label>
          <input type="text" name="finder_name" placeholder="e.g., Juan Dela Cruz" required>
        </div>
        <div class="form-group">
          <label>Finder's Contact / Student ID</label>
          <input type="text" name="finder_contact" placeholder="e.g., 0917-123-4567">
        </div>
      </div>

      <p class="form-note">
        <strong>Note:</strong> <em>Date Registered</em> is recorded automatically upon submission, and the 1–2 year retention timer starts automatically.
      </p>

      <button type="submit" class="btn-primary" style="width:100%;">Save Record & Queue RFID Deposit</button>
    </form>
  </div>
</div>

<!-- MODAL 2: AUTHORIZE CLAIM -->
<div class="modal" id="claimModal">
  <div class="modal-content">
    <div class="modal-header">
      <h3>Authorize Item Claim — Box <span id="claimBoxLabel"></span></h3>
      <button class="close-btn" onclick="closeModals()">&times;</button>
    </div>
    <form method="POST">
      <input type="hidden" name="action" value="claim">
      <input type="hidden" name="box_id" id="claimBoxInput">
      <p style="font-size:14px;">Releasing Item: <strong id="claimItemLabel"></strong></p>
      <div class="form-group">
        <label>Claimant Full Name *</label>
        <input type="text" name="claimant_name" placeholder="Full Name of Owner" required>
      </div>
      <div class="form-group">
        <label>Verified ID Number / Contact *</label>
        <input type="text" name="claimant_id" placeholder="e.g., Student/Employee ID or Phone #" required>
      </div>
      <button type="submit" class="btn-primary" style="width:100%; background:#059669;">Approve Claim & Enable RFID Unlock</button>
    </form>
  </div>
</div>

<!-- MODAL 3: VIEW FULL ITEM RECORD -->
<div class="modal" id="detailsModal">
  <div class="modal-content">
    <div class="modal-header">
      <h3>Complete Item & Custody Record</h3>
      <button class="close-btn" onclick="closeModals()">&times;</button>
    </div>
    <div id="detailsBody" style="font-size:14px; line-height:1.7;"></div>
  </div>
</div>

<script>
function filterTable(tag, cardEl) {
  document.querySelectorAll('.kpi-card').forEach(c => c.classList.remove('active'));
  cardEl.classList.add('active');
  document.getElementById('filterLabel').innerText = `(Showing: ${tag})`;

  document.querySelectorAll('#inventoryTable tbody tr').forEach(row => {
    const rowTags = row.getAttribute('data-tags');
    row.style.display = (tag === 'ALL' || rowTags.includes(tag)) ? '' : 'none';
  });
}

function openRegisterModal(boxId) {
  document.getElementById('regBoxSelect').value = boxId;
  const now = new Date();
  now.setMinutes(now.getMinutes() - now.getTimezoneOffset());
  document.getElementById('foundDateTimeInput').value = now.toISOString().slice(0, 16);
  document.getElementById('registerModal').classList.add('open');
}

function openClaimModal(boxId, itemName) {
  document.getElementById('claimBoxInput').value = boxId;
  document.getElementById('claimBoxLabel').innerText = boxId;
  document.getElementById('claimItemLabel').innerText = itemName;
  document.getElementById('claimModal').classList.add('open');
}

function openDetailsModal(item) {
  document.getElementById('detailsBody').innerHTML = `
    <p><strong>Compartment:</strong> Box ${item.box_id} (RFID: ${item.tag_uid})</p>
    <p><strong>Current Status:</strong> ${item.status}</p>
    <p><strong>Item Name:</strong> ${item.item_name} (${item.category})</p>
    <p><strong>Description:</strong> ${item.item_description}</p>
    <hr>
    <p><strong>Where Found:</strong> ${item.found_location}</p>
    <p><strong>Date & Time Found:</strong> ${item.found_datetime}</p>
    <p><strong>Found By:</strong> ${item.finder_name} (${item.finder_contact || 'No contact'})</p>
    <hr>
    <p><strong>Date Registered (Auto):</strong> ${item.date_registered} (${item.days_stored} days in storage)</p>
    <p><strong>Authorized Claimant:</strong> ${item.claimant_name || 'Not yet claimed'} ${item.claimant_id ? '(' + item.claimant_id + ')' : ''}</p>
  `;
  document.getElementById('detailsModal').classList.add('open');
}

function closeModals() {
  document.querySelectorAll('.modal').forEach(m => m.classList.remove('open'));
}

setInterval(() => {
  const anyModalOpen = document.querySelector('.modal.open');
  if (!anyModalOpen) location.reload();
}, 6000);
</script>
</body>
</html>