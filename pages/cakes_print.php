<?php
require_once __DIR__.'/../includes/auth.php';
require_once __DIR__.'/../includes/cakes.php';
require_once __DIR__.'/../includes/wedding_info.php';
requireLogin();if(!(isAdmin()||hasPermission('cakes')))denyAccess();
$db=getDB();$wid=currentWeddingId();
function cp_h(mixed $s):string{return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
foreach(['q','side','relation','state','include','rels'] as $key)if(isset($_GET[$key])&&!is_string($_GET[$key])){http_response_code(400);exit('篩選格式不正確');}
$q=trim($_GET['q']??'');$side=$_GET['side']??'';$relation=$_GET['relation']??'';$state=$_GET['state']??'';$include=$_GET['include']??'all';
$options=array_merge(admin_list_options($db),[['id'=>CAKE_EXTRA_SIDE,'label'=>'手動加入（非賓客）','children'=>[]]]);if(mb_strlen($q)>100||!in_array($side,array_merge([''],array_column($options,'id')),true)||!in_array($state,['','unset','zero','positive'],true)||($relation!==''&&!in_array($relation,array_column(array_merge(...array_column($options,'children')),'id'),true))||!in_array($include,['all','positive'],true)){http_response_code(400);exit('篩選條件不正確');}
// G36（2026-12-03）：rels＝以逗號分隔的「大分類id:細項id」（直接歸在大分類者細項為空），只輸出所選關係
$rels=null;$relLabels=[];
if(isset($_GET['rels'])&&$_GET['rels']!==''){
 $keys=array_values(array_unique(explode(',',$_GET['rels'])));$valid=[];
 foreach($options as $o){$valid[$o['id'].':']=$o['label'];foreach($o['children'] as $c)$valid[$o['id'].':'.$c['id']]=$o['label'].'-'.$c['label'];}
 if(count($keys)>300){http_response_code(400);exit('篩選條件不正確');}
 foreach($keys as $k)if(!isset($valid[$k])){http_response_code(400);exit('篩選條件不正確');}
 $rels=array_flip($keys);foreach($valid as $k=>$label)if(isset($rels[$k]))$relLabels[]=$label;
}
$rows=array_values(array_filter(cake_rows($db,$wid),static function($g)use($q,$side,$relation,$state,$include,$rels){
 if($rels!==null&&!isset($rels[$g['_side'].':'.$g['_relation']]))return false;
 return ($q===''||mb_stripos($g['name'],$q)!==false)&&($side===''||$g['_side']===$side)&&($relation===''||$g['_relation']===$relation)
  &&($state===''||($state==='unset'?!$g['archived']&&$g['planned_boxes']===null:($state==='zero'?$g['planned_boxes']===0:$g['planned_boxes']>0)))
  &&($include==='all'||$g['planned_boxes']>0||$g['received_boxes']>0);
}));
$stats=cake_stats($db,$wid);$st=$db->prepare('SELECT * FROM weddings WHERE id=?');$st->execute([$wid]);$w=$st->fetch()?:[];
$printedPlan=array_sum(array_column($rows,'planned_boxes'));$printedActual=array_sum(array_column($rows,'received_boxes'));
$now=(new DateTime('now',new DateTimeZone('Asia/Taipei')))->format('Y/m/d H:i');
?>
<!doctype html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>喜餅總表_<?=date('Ymd')?></title>
<style>
@page{size:A4 portrait;margin:14mm;@bottom-right{content:"第 " counter(page) " 頁";font-size:10pt;color:#74695c}}
*{box-sizing:border-box}body{margin:0;color:#3d362e;background:#f3eee5;font-family:'Microsoft JhengHei','PingFang TC',sans-serif}.print-tools{display:flex;justify-content:center;gap:10px;padding:12px;background:#fff;border-bottom:1px solid #d9c6a5}.print-tools button{font:inherit;padding:9px 15px;border:1px solid #9c7f52;background:#fff;border-radius:18px;color:#3d362e}.paper{max-width:210mm;padding:14mm;margin:12px auto;background:#fff}header{border-bottom:2px solid #9c7f52;padding-bottom:10px;display:flex;justify-content:space-between;align-items:flex-end;gap:10px}h1{font-size:20pt;margin:0 0 5px}.meta{font-size:10pt;color:#74695c}.totals{font-size:11pt;line-height:1.8;margin:12px 0}table{border-collapse:collapse;width:100%;table-layout:fixed;font-size:11pt}thead{display:table-header-group}th,td{padding:8px 6px;text-align:left;border-bottom:1px solid #e6dcc8;overflow-wrap:anywhere}th{font-weight:500;background:#f4eddf}th:nth-child(1){width:40%}th:nth-child(2),th:nth-child(3){width:13%}th:nth-child(4){width:10%}th:last-child{width:24%}th:nth-child(2),th:nth-child(3),th:nth-child(4),td.c{text-align:center}td.chk{text-align:center;line-height:0}.chk-box{display:inline-block;width:4.6mm;height:4.6mm;border:0.35mm solid #5e5448;border-radius:0.8mm;vertical-align:middle}tr{break-inside:avoid}tr.group{break-after:avoid}tr.group td{font-weight:500;color:#9c7f52;padding-top:15px}.print-note{font-size:10pt;color:#74695c;margin-top:15px}.empty{padding:20px;text-align:center}
.range{background:#f4eddf;border-radius:2mm;padding:2mm 3mm;font-size:10.5pt;line-height:1.6;margin:0 0 4mm}
@media print{body{background:#fff}.print-tools{display:none}.paper{margin:0;padding:0;max-width:none}}
@media screen and (max-width:600px){.paper{padding:12px;margin:8px 0}header{display:block}table{font-size:12px}th,td{padding:7px 4px}h1{font-size:22px}.totals{font-size:12px}}
</style></head><body><div class="print-tools"><button type="button" onclick="window.print()">列印／另存 PDF</button><button type="button" onclick="window.close()">關閉</button></div><main class="paper"><header><div><h1>喜餅發放總表</h1><div class="meta"><?=cp_h(wedding_site_title($w))?> · <?=cp_h($w['wedding_date']??'')?></div></div><div class="meta">輸出時間 <?=cp_h($now)?></div></header>
<div class="totals">全場：喜餅總數 <?=$stats['total_boxes']?> 盒 · 設定 <?=$stats['planned_boxes']?> 盒 · 預計剩餘 <?=$stats['expected_remaining']?> 盒<br>全場：實領 <?=$stats['received_boxes']?> 盒 · 剩餘 <?=$stats['remaining_boxes']?> 盒 · 未設定 <?=$stats['groups_unset']?> 組<br>本次名單：<?=count($rows)?> 組 · 設定 <?=$printedPlan?> 盒 · 實領 <?=$printedActual?> 盒<?=($q!==''||$side!==''||$state!==''||$include!=='all')?'（依篩選條件）':($rels!==null?'（依關係範圍）':'')?></div>
<?php if($rels!==null):?><div class="range">輸出範圍：<?=cp_h(implode('、',$relLabels))?>　共 <?=count($rows)?> 組・設定 <?=$printedPlan?> 盒</div><?php endif;?>
<table><thead><tr><th>賓客姓名</th><th>設定發放</th><th>實際領取</th><th>核對</th><th>喜餅備註</th></tr></thead><tbody>
<?php foreach($options as $o):$group=array_values(array_filter($rows,static fn($g)=>$g['_side']===$o['id']));if(!$group)continue;?>
<tr class="group"><td colspan="5"><?=cp_h($o['label'])?> · 設定 <?=array_sum(array_column($group,'planned_boxes'))?> 盒／實領 <?=array_sum(array_column($group,'received_boxes'))?> 盒</td></tr>
<?php foreach($group as $g):?><tr><td><?=cp_h($g['name'])?><?=$g['archived']?'（名單已移除）':''?><?=!empty($g['extra'])&&($g['role']??'')!==''?'（'.cp_h($g['role']).'）':''?></td><td class="c"><?=$g['planned_boxes']===null?'未設定':$g['planned_boxes'].' 盒'?></td><td class="c"><?=$g['received_boxes']===null?'':$g['received_boxes'].' 盒'?></td><td class="chk"><span class="chk-box" aria-label="核對"></span></td><td><?=cp_h($g['cake_note'])?></td></tr><?php endforeach;endforeach;?>
<?php if(!$rows):?><tr><td colspan="5" class="empty">沒有符合條件的名單</td></tr><?php endif;?></tbody></table><div class="print-note">紙本核對欄不會更新系統領取紀錄。</div></main><script>window.addEventListener('load',()=>{document.fonts.ready.then(()=>window.print())});</script></body></html>
