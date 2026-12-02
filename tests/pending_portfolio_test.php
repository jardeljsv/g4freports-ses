<?php
require_once dirname(__DIR__).'/inc/autoload.php';
use GlpiPlugin\G4freports\Ses\PendingPortfolio;
use GlpiPlugin\G4freports\Ses\MonthlyExport;
use GlpiPlugin\G4freports\Ses\Monthly\V1\Profile;
use GlpiPlugin\G4freports\Ses\Monthly\V5\DocxExporter;
use GlpiPlugin\G4freports\Ses\Monthly\V4\DocxExporter as PreviousExporter;
function pendingCheck($ok,string $msg):void {if(!$ok)throw new RuntimeException($msg);}
$rows=[
 ['kind'=>'total','id'=>0,'active_total'=>4],
 ['kind'=>'ticket','id'=>1,'category_id'=>7,'category'=>'Rede','begin_waiting_date'=>'2026-11-01 12:00:00','date_mod'=>'2026-11-20 12:00:00','time_to_resolve'=>'2026-11-15 12:00:00'],
 ['kind'=>'ticket','id'=>2,'category_id'=>7,'category'=>'Rede','begin_waiting_date'=>'2026-12-01 12:00:00','date_mod'=>'2026-12-01 12:00:00','time_to_resolve'=>null],
 ['kind'=>'technician','id'=>1,'actor_id'=>5,'label'=>'Teste A'],
 ['kind'=>'technician','id'=>1,'actor_id'=>5,'label'=>'Teste A'],
 ['kind'=>'technician','id'=>1,'actor_id'=>6,'label'=>'Teste B'],
 ['kind'=>'group','id'=>1,'actor_id'=>55,'label'=>'Suporte N1'],
];
$reasons=[['ticket_id'=>1,'reason_id'=>2,'label'=>'Aguardando usuário'],['ticket_id'=>1,'reason_id'=>2,'label'=>'Aguardando usuário']];
$p=PendingPortfolio::summarize($rows,$reasons,'2026-12-02 12:00:00');
pendingCheck($p['total']===2 && $p['active']===4 && $p['active_share']==50,'Distinct portfolio');
pendingCheck($p['aged30']===1 && $p['stale7']===1 && $p['stale15']===0,'Age and stale thresholds');
pendingCheck($p['mean_days']==16 && $p['nominal_overdue']===1,'Age average and nominal deadline');
pendingCheck($p['no_tech']===1 && $p['no_group']===1 && $p['unknown_reason']===1,'Missing assignments');
pendingCheck($p['category'][0]['count']===2,'Category count');
foreach($p['technician'] as $r)pendingCheck($r['count']===1,'No duplicate assignment');
foreach($p['reason'] as $r)pendingCheck($r['count']===1,'No duplicate reason');
$q=PendingPortfolio::summarize($rows,null,'2026-12-02 12:00:00');
pendingCheck(!$q['reasons_available'] && !$q['reason'],'Unavailable reasons not classified as missing');
$empty=PendingPortfolio::summarize([['kind'=>'total','id'=>0,'active_total'=>0]],[],'2026-12-02 12:00:00');
pendingCheck($empty['total']===0 && $empty['mean_days']===null && $empty['active_share']===null,'Empty portfolio');
$p['as_of']='2026-12-02 12:00:00';$p['entity_id']=1;
$doc=new DocxExporter();$method=new ReflectionMethod(DocxExporter::class,'pendingChapter');$method->setAccessible(true);
$xml=$method->invoke($doc,$p,'Ação manual de teste');
foreach(['8.1','8.2','8.3','8.4','8.5','02/12/2026','não o saldo histórico','Ação manual de teste','Aguardando usuário','Teste A','Rede'] as $v)pendingCheck(strpos($xml,$v)!==false,'Word contains '.$v);
pendingCheck(strpos($method->invoke($doc,['available'=>false],''),'não está disponível')!==false,'Unavailable portfolio narrative');
$s=['schema_version'=>Profile::SCHEMA,'rules_version'=>Profile::RULES,'severity_review'=>[],'pending_portfolio'=>$p];
pendingCheck(MonthlyExport::profile(MonthlyExport::stamp($s))==='ses-monthly-v5','New profile');
$old=$s; $old['monthly_export']=['profile'=>'ses-monthly-v4'];
pendingCheck(MonthlyExport::profile($old)==='ses-monthly-v4','Previous portfolio profile preserved');
foreach (['Responsável sugerido','Prazo sugerido','Até 2 dias úteis','Até 5 dias úteis'] as $v) pendingCheck(strpos($xml,$v)===false,'Removed action column or value '.$v);
pendingCheck(strpos($xml,'Ação proposta')!==false && strpos($xml,'Monitorar a carteira')!==false,'Actions retained');
$oldMethod=new ReflectionMethod(PreviousExporter::class,'pendingChapter');
$oldMethod->setAccessible(true);
pendingCheck(strpos($oldMethod->invoke(new PreviousExporter(),$p,''),'Prazo sugerido')!==false,'Archived V4 unchanged');
unset($s['pending_portfolio']);
pendingCheck(MonthlyExport::profile(MonthlyExport::stamp($s))==='ses-monthly-v3','RC2 preserved');
echo "Pending portfolio tests OK\n";
