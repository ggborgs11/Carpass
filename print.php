<?php
declare(strict_types=1);
session_start();
require __DIR__ . '/config.php';
if (empty($_SESSION['user'])) { http_response_code(403); exit('Please sign in.'); }
$pdo=db(); $me=$_SESSION['user'];
$raw=$_POST['ids']??($_GET['ids']??[]);
if (!is_array($raw)) $raw=[$raw];
if (!$raw && isset($_GET['id'])) $raw=[$_GET['id']];
$ids=[];
foreach($raw as $value){$n=filter_var($value,FILTER_VALIDATE_INT);if($n!==false && $n>0 && !in_array($n,$ids,true))$ids[]=$n;}
$ids=array_slice($ids,0,4);
if (!$ids) { http_response_code(400); exit('No application IDs were received. Return to History, tick the forms you want, then click Print Selected Forms.'); }
$one=$pdo->prepare("SELECT a.*,u.full_name requester,d.driver_name,v.car_name,v.plate_no,m.full_name manager_name,ab.full_name admin_name,go.full_name guard_out_name,gi.full_name guard_in_name FROM applications a JOIN users u ON u.id=a.requester_id LEFT JOIN drivers d ON d.id=a.assigned_driver_id LEFT JOIN vehicles v ON v.id=a.assigned_vehicle_id LEFT JOIN users m ON m.id=a.manager_id LEFT JOIN users ab ON ab.id=a.assigned_by LEFT JOIN users go ON go.id=a.gate_out_by LEFT JOIN users gi ON gi.id=a.gate_in_by WHERE a.id=? LIMIT 1");
$forms=[];
$missingIds=[];
foreach($ids as $wanted){
 $one->execute([$wanted]);
 $record=$one->fetch(PDO::FETCH_ASSOC);
 if($record){$forms[]=$record;}else{$missingIds[]=$wanted;}
}
if (!$forms) { http_response_code(404); exit('No selected applications were found. IDs received: '.htmlspecialchars(implode(', ',$ids),ENT_QUOTES,'UTF-8')); }
foreach($forms as $a){
 if ($me['role']==='user' && (int)$a['requester_id']!==(int)$me['id']) { http_response_code(403); exit('Access denied.'); }
 if ($me['role']==='manager' && $a['manager_id'] && (int)$a['manager_id']!==(int)$me['id']) { http_response_code(403); exit('Access denied.'); }
}
function ph($v): string { return htmlspecialchars((string)($v??''),ENT_QUOTES,'UTF-8'); }
function renderVehicleForm(array $a,int $copy,int $total): void {
 $distance=($a['gate_in_km']!==null && $a['gate_out_km']!==null)?number_format((float)$a['gate_in_km']-(float)$a['gate_out_km'],1).' KM':'';
 ?>
<section class="copy print-form" data-form-index="<?=$copy?>">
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
<div class="foot"><span>YUMEX PHILIPPINES CORPORATION · <?=ph($a['reference_no'])?></span><span>Form <?=$copy?> of <?=$total?></span></div>
</section>
<?php } ?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Authority to Use Vehicle - Selected Forms</title><style>
@page{size:A4 portrait;margin:3mm}
*{box-sizing:border-box}
body{font:7px Arial,sans-serif;color:#111;margin:0;background:#fff}
.actions{display:flex;justify-content:center;align-items:center;gap:8px;margin:10px auto;flex-wrap:wrap}
.actions button{border:0;border-radius:5px;padding:8px 15px;background:#65afe8;color:#12395c;font-weight:bold;cursor:pointer}
.actions .count{font-weight:bold;padding:0 8px}
.sheet{width:204mm;min-height:291mm;height:auto;display:grid !important;grid-template-columns:repeat(2,minmax(0,1fr)) !important;grid-auto-rows:144.5mm;grid-auto-flow:row;align-content:start;gap:2mm}
.copy{display:block !important;grid-column:auto;grid-row:auto;width:100%;min-width:0;height:144.5mm;border:.35mm solid #333;padding:2.2mm;position:relative;overflow:hidden;break-inside:avoid}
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
@media screen{body{background:#e9f2f9}.sheet{max-width:210mm;margin:0 auto;background:white;box-shadow:0 2px 14px #0002}}
@media print{@page{size:A4 portrait;margin:3mm}.actions{display:none !important}.sheet{display:grid !important;width:204mm !important;min-height:291mm;height:auto !important;grid-template-columns:repeat(2,minmax(0,1fr)) !important;grid-auto-rows:144.5mm;grid-auto-flow:row;gap:2mm;margin:0;padding:0}.copy{display:block !important;grid-column:auto;grid-row:auto;width:100% !important;height:144.5mm !important;min-height:144.5mm;break-inside:avoid;page-break-inside:avoid;print-color-adjust:exact;-webkit-print-color-adjust:exact}}
</style></head><body>
<div class="actions"><span class="count">Loaded <?=count($forms)?> of <?=count($ids)?> selected</span><button type="button" onclick="if(history.length>1){history.back()}else{location.href='index.php?page=history'}">Back</button><button type="button" id="minusForms" aria-label="Print fewer forms">−</button><span class="count" id="formCount"><?=count($forms)?> form(s)</span><button type="button" id="plusForms" aria-label="Print more forms">+</button><button type="button" onclick="window.print()">Print</button><span class="count">Maximum 4 different forms · no duplicates</span></div>
<main class="sheet" id="printSheet"><?php foreach($forms as $i=>$a) renderVehicleForm($a,$i+1,count($forms)); ?></main>
<script>
(function(){
 const cards=[...document.querySelectorAll('.print-form')];
 let visible=cards.length;
 const count=document.getElementById('formCount'),minus=document.getElementById('minusForms'),plus=document.getElementById('plusForms');
 function update(){cards.forEach((card,i)=>card.style.display=i<visible?'block':'none');count.textContent=visible+' form(s)';minus.disabled=visible<=1;plus.disabled=visible>=cards.length||visible>=4;}
 minus.addEventListener('click',()=>{visible=Math.max(1,visible-1);update();});
 plus.addEventListener('click',()=>{visible=Math.min(cards.length,4,visible+1);update();});
 update();
})();
</script></body></html>
