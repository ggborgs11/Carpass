<?php
declare(strict_types=1);
session_start();
require __DIR__ . '/config.php';
if (empty($_SESSION['user'])) { http_response_code(403); exit('Please sign in.'); }
$pdo=db(); $me=$_SESSION['user']; $id=(int)($_GET['id']??0);
$s=$pdo->prepare("SELECT a.*,u.full_name requester,d.driver_name,v.car_name,v.plate_no,m.full_name manager_name,ab.full_name admin_name,go.full_name guard_out_name,gi.full_name guard_in_name FROM applications a JOIN users u ON u.id=a.requester_id LEFT JOIN drivers d ON d.id=a.assigned_driver_id LEFT JOIN vehicles v ON v.id=a.assigned_vehicle_id LEFT JOIN users m ON m.id=a.manager_id LEFT JOIN users ab ON ab.id=a.assigned_by LEFT JOIN users go ON go.id=a.gate_out_by LEFT JOIN users gi ON gi.id=a.gate_in_by WHERE a.id=?");
$s->execute([$id]); $a=$s->fetch();
if (!$a) { http_response_code(404); exit('Application not found.'); }
if ($me['role']==='user' && (int)$a['requester_id']!==(int)$me['id']) { http_response_code(403); exit('Access denied.'); }
if ($me['role']==='manager' && $a['manager_id'] && (int)$a['manager_id']!==(int)$me['id']) { http_response_code(403); exit('Access denied.'); }
function ph($v): string { return htmlspecialchars((string)($v??''),ENT_QUOTES,'UTF-8'); }
$distance=($a['gate_in_km']!==null && $a['gate_out_km']!==null)?number_format((float)$a['gate_in_km']-(float)$a['gate_out_km'],1).' KM':'';
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Authority to Use Vehicle - <?=ph($a['reference_no'])?></title><style>
@page{size:A4 portrait;margin:3mm}
*{box-sizing:border-box}
body{font:7px Arial,sans-serif;color:#111;margin:0;background:#fff}
.actions{display:flex;justify-content:center;gap:8px;margin:10px auto}
.actions button{border:0;border-radius:5px;padding:9px 18px;background:#65afe8;color:#12395c;font-weight:bold;cursor:pointer}
.sheet{height:291mm;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));grid-template-rows:repeat(2,minmax(0,1fr));gap:2mm}
.copy{height:144.5mm;border:.35mm solid #333;padding:2.2mm;position:relative;overflow:hidden;break-inside:avoid}
.copy:before{content:'';position:absolute;inset:0;background:url('assets/yumex-logo.svg') center 58%/70% auto no-repeat;opacity:.035;pointer-events:none}
.copy>*{position:relative}
.head{display:grid;grid-template-columns:24mm 1fr 20mm;gap:1mm;align-items:center;border-bottom:.25mm solid #777;padding-bottom:1.2mm}
.logo{width:23mm;height:auto}
.company{text-align:center;font-size:7.5px;font-weight:bold;line-height:1.35}
.code{text-align:right;font-size:6px}
.title{text-align:center;font-size:9px;font-weight:bold;margin:2mm 0 1.5mm}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:1.5mm}
.field{margin-bottom:1.1mm}
.label{font-weight:bold;font-size:6px;text-transform:uppercase;color:#333}
.value{min-height:4mm;border-bottom:.2mm solid #777;padding:.5mm .3mm;font-size:7px;overflow-wrap:anywhere}
.route{display:grid;grid-template-columns:1fr 1fr;gap:2mm;margin:1mm 0}
.purpose{min-height:10mm;border-bottom:.2mm solid #777;padding:1mm .4mm;white-space:pre-wrap;overflow-wrap:anywhere}
.checks{display:flex;justify-content:space-between;gap:1mm;margin:1.5mm 0;font-size:6.5px}
.signs{display:grid;grid-template-columns:1fr 1fr;gap:2mm 3mm;margin-top:2mm}
.sign{border-top:.2mm solid #555;padding-top:.8mm;min-height:7mm;font-size:6px;overflow-wrap:anywhere}
.sign strong{font-size:6.5px}
.foot{display:flex;justify-content:space-between;border-top:.2mm solid #aaa;padding-top:1mm;margin-top:1mm;font-size:5.5px}
@media screen{body{background:#e9f2f9}.sheet{max-width:210mm;margin:0 auto;background:white;box-shadow:0 2px 14px #0002}.copy{background:rgba(255,255,255,.98)}}
@media print{.actions{display:none}.sheet{width:204mm;height:291mm}.copy{print-color-adjust:exact;-webkit-print-color-adjust:exact}}
</style></head><body>
<div class="actions"><button type="button" onclick="if(history.length>1){history.back()}else{location.href='index.php?page=history'}">Back</button><button type="button" onclick="window.print()">Print 4 Forms</button></div>
<main class="sheet"><?php for($copy=1;$copy<=4;$copy++):?>
<section class="copy">
<div class="head"><img class="logo" src="assets/yumex-logo.svg" alt="Yumex"><div class="company">YUMEX PHILIPPINES CORPORATION<br>GENERAL AFFAIRS DEPARTMENT</div><div class="code">YPC-AD-046-R1<br><?=ph($a['reference_no'])?></div></div>
<div class="title">AUTHORITY TO USE VEHICLE</div>
<div class="grid2">
<div>
<div class="field"><div class="label">Requesting Division / Department</div><div class="value"><?=ph($a['department'])?></div></div>
<div class="field"><div class="label">Authorized Driver</div><div class="value"><?=ph($a['driver_name'])?></div></div>
<div class="field"><div class="label">Car Name / Plate No.</div><div class="value"><?=ph($a['car_name'])?> / <?=ph($a['plate_no'])?></div></div>
<div class="field"><div class="label">Date of Application</div><div class="value"><?=ph($a['application_date'])?></div></div>
</div>
<div>
<div class="field"><div class="label">Prepared By</div><div class="value"><?=ph($a['requester'])?></div></div>
<div class="field"><div class="label">Status</div><div class="value"><?=ph(strtoupper(str_replace('_',' ',$a['status'])))?></div></div>
<div class="field"><div class="label">Departure Time</div><div class="value"><?=ph(substr((string)$a['departure_time'],0,5))?></div></div>
<div class="field"><div class="label">Arrival Time</div><div class="value"><?=ph($a['gate_in_time']?date('h:i A',strtotime($a['gate_in_time'])):'')?></div></div>
</div></div>
<div class="route"><div><div class="label">FROM</div><div class="value"><?=ph($a['from_location'])?></div></div><div><div class="label">TO / DESTINATION</div><div class="value"><?=ph($a['destination'])?></div></div></div>
<div class="label">Purpose / Remarks</div><div class="purpose"><?=ph($a['purpose'])?></div>
<div class="grid2" style="margin-top:1.5mm">
<div><div class="label">Gate Out KM / Time</div><div class="value"><?=ph($a['gate_out_km'])?> / <?=ph($a['gate_out_time'])?></div></div>
<div><div class="label">Gate In KM / Time</div><div class="value"><?=ph($a['gate_in_km'])?> / <?=ph($a['gate_in_time'])?> <?=ph($distance?'('.$distance.')':'')?></div></div>
</div>
<div class="checks"><span><?=$a['gasoline']?'☑':'☐'?> GASOLINE</span><span><?=$a['oil']?'☑':'☐'?> OIL</span><span><?=$a['others']?'☑':'☐'?> OTHERS: <?=ph($a['others_detail'])?></span></div>
<div class="field"><div class="label">Manager Remarks</div><div class="value"><?=ph($a['manager_remarks'])?></div></div>
<div class="signs">
<div class="sign"><strong>Prepared By: <?=ph($a['requester'])?></strong><br>Applicant</div>
<div class="sign"><strong>Approved By: <?=ph($a['manager_name'])?></strong><br>Manager</div>
<div class="sign"><strong>Approved By: <?=ph($a['admin_name'])?></strong><br>Admin / Vehicle Assignment</div>
<div class="sign"><strong>Guard Out: <?=ph($a['guard_out_name'])?><br>Guard In: <?=ph($a['guard_in_name'])?></strong><br>Gate Transaction Recorded By</div>
</div>
<div class="foot"><span>YUMEX PHILIPPINES CORPORATION · <?=ph($a['reference_no'])?></span><span>Retention Period: 3 years · Copy <?=$copy?></span></div>
</section><?php endfor;?></main></body></html>
