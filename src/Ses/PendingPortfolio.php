<?php
namespace GlpiPlugin\G4freports\Ses;

use GlpiPlugin\G4freports\Database\MysqlClient;
use GlpiPlugin\G4freports\Database\ConnectionException;

/** Current operational portfolio, explicitly independent of the monthly solved population. */
final class PendingPortfolio
{
    public static function extract(MysqlClient $db, array $input, array &$warnings): array
    {
        $entity = (int)($input['entity_id'] ?? 1);
        $base = ['basis'=>'current','entity_id'=>$entity,'available'=>false];
        $at = (new \DateTimeImmutable('now', new \DateTimeZone('America/Sao_Paulo')))->format('Y-m-d H:i:s');
        $base['as_of'] = $at;
        try {
            // One statement: consistent current ticket and assignment snapshot, no log scan.
            $rows = $db->fetchAll(<<<'SQL'
WITH active AS (
 SELECT id,status,begin_waiting_date,date_mod,time_to_resolve,itilcategories_id
 FROM glpi_tickets WHERE entities_id = ? AND is_deleted = 0 AND status IN (1,2,3,4)
), pending AS (SELECT * FROM active WHERE status = 4)
SELECT p.id,p.begin_waiting_date,p.date_mod,p.time_to_resolve,
 p.itilcategories_id AS category_id,c.completename AS category,
 'ticket' AS kind,0 AS actor_id,'' AS label,
 (SELECT COUNT(*) FROM active) AS active_total
FROM pending p LEFT JOIN glpi_itilcategories c ON c.id=p.itilcategories_id
UNION ALL
SELECT p.id,NULL,NULL,NULL,0,NULL,'technician',a.users_id,
 COALESCE(NULLIF(TRIM(CONCAT_WS(' ',u.firstname,u.realname)),''),u.name),0
FROM pending p JOIN glpi_tickets_users a ON a.tickets_id=p.id AND a.type=2
LEFT JOIN glpi_users u ON u.id=a.users_id
UNION ALL
SELECT p.id,NULL,NULL,NULL,0,NULL,'group',a.groups_id,g.name,0
FROM pending p JOIN glpi_groups_tickets a ON a.tickets_id=p.id AND a.type=2
LEFT JOIN glpi_groups g ON g.id=a.groups_id
UNION ALL
SELECT 0,NULL,NULL,NULL,0,NULL,'total',0,'',(SELECT COUNT(*) FROM active)
SQL
, [$entity], 100000);
            $reasons = null;
            try {
                // Direct links and links to ticket followups. Never infer a reason from free text.
                $reasons = $db->fetchAll(<<<'SQL'
WITH pending AS (
 SELECT id FROM glpi_tickets WHERE entities_id=? AND is_deleted=0 AND status=4
)
SELECT DISTINCT p.id AS ticket_id,r.pendingreasons_id AS reason_id,m.name AS label
FROM pending p JOIN glpi_pendingreasons_items r ON r.itemtype='Ticket' AND r.items_id=p.id
LEFT JOIN glpi_pendingreasons m ON m.id=r.pendingreasons_id
UNION
SELECT DISTINCT p.id,r.pendingreasons_id,m.name
FROM pending p JOIN glpi_itilfollowups f ON f.itemtype='Ticket' AND f.items_id=p.id
JOIN glpi_pendingreasons_items r ON r.itemtype='ITILFollowup' AND r.items_id=f.id
LEFT JOIN glpi_pendingreasons m ON m.id=r.pendingreasons_id
SQL
, [$entity], 100000);
            } catch (ConnectionException $e) {
                $warnings[] = 'Gestão de pendências: motivos não disponíveis para esta extração.';
            }
            return array_merge($base,self::summarize($rows,$reasons,$at));
        } catch (ConnectionException $e) {
            $warnings[] = 'Gestão de pendências: leitura complementar indisponível; a medição contratual foi preservada.';
            return $base;
        }
    }

    public static function summarize(array $rows, ?array $reasons, string $at): array
    {
        $zone = new \DateTimeZone('America/Sao_Paulo');
        $now = new \DateTimeImmutable($at,$zone);
        $tickets=[]; $actors=[]; $active=0; $reasonMap=[];
        foreach ($rows as $r) {
            $id=(int)$r['id'];
            if ($r['kind']==='total') { $active=(int)$r['active_total']; continue; }
            if ($r['kind']==='ticket') $tickets[$id]=$r;
            elseif (in_array($r['kind'],['technician','group'],true) && (int)$r['actor_id']>0)
                $actors[$id][$r['kind']][(int)$r['actor_id']] = trim((string)$r['label']) ?: '#'.$r['actor_id'];
        }
        foreach ($reasons ?? [] as $r) {
            $id=(int)$r['ticket_id']; $rid=(int)$r['reason_id'];
            if ($rid>0) $reasonMap[$id][$rid]=trim((string)$r['label']) ?: 'Motivo #'.$rid;
        }
        $summary=['available'=>true,'total'=>count($tickets),'active'=>$active,'aged30'=>0,'stale7'=>0,'stale15'=>0,
            'no_tech'=>0,'no_group'=>0,'nominal_overdue'=>0,'unknown_age'=>0,'unknown_update'=>0,'unknown_reason'=>0,
            'reasons_available'=>$reasons!==null,'mean_days'=>null];
        $rank=['technician'=>[],'group'=>[],'category'=>[],'reason'=>[]]; $sum=0;$known=0;
        $days=static function ($v) use ($now,$zone): ?float {
            if (!is_string($v) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$v)) return null;
            $d=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$v,$zone);
            if (!$d || $d->format('Y-m-d H:i:s')!==$v || $d>$now) return null;
            return ($now->getTimestamp()-$d->getTimestamp())/86400;
        };
        foreach ($tickets as $id=>$t) {
            $age=$days($t['begin_waiting_date']); $stale=$days($t['date_mod']);
            if ($age===null) $summary['unknown_age']++; else { $sum+=$age;$known++;if($age>30)$summary['aged30']++; }
            if ($stale===null) $summary['unknown_update']++; else {if($stale>7)$summary['stale7']++;if($stale>15)$summary['stale15']++;}
            if ($days($t['time_to_resolve'])>0) $summary['nominal_overdue']++;
            $tech=$actors[$id]['technician']??[];$groups=$actors[$id]['group']??[];
            if (!$tech) $summary['no_tech']++;
            if (!$groups) $summary['no_group']++;
            $cat=(int)$t['category_id'];
            $sets=['technician'=>$tech?:[0=>'Sem técnico atribuído'],'group'=>$groups?:[0=>'Sem grupo atribuído'],
                'category'=>[$cat=>trim((string)$t['category']) ?: ($cat?'Categoria #'.$cat:'Sem categoria')]];
            if ($reasons!==null) {
                $rr=$reasonMap[$id]??[];
                if (!$rr) $summary['unknown_reason']++;
                $sets['reason']=$rr?:[0=>'Motivo não identificado'];
            }
            foreach ($sets as $kind=>$labels) foreach ($labels as $key=>$label) {
                if (!isset($rank[$kind][$key])) $rank[$kind][$key]=['label'=>$label,'count'=>0,'age_sum'=>0,'age_count'=>0,'stale7'=>0];
                $v=&$rank[$kind][$key];$v['count']++;
                if ($age!==null) {$v['age_sum']+=$age;$v['age_count']++;}
                if ($stale!==null && $stale>7) $v['stale7']++;
                unset($v);
            }
        }
        $summary['mean_days']=$known?$sum/$known:null;
        $summary['active_share']=$active>0?100*count($tickets)/$active:null;
        foreach ($rank as $kind=>$values) {
            $values=array_values($values);
            usort($values,static function($a,$b){return $b['count']<=>$a['count'] ?: strcmp($a['label'],$b['label']);});
            foreach ($values as &$v) {
                $v['mean_days']=$v['age_count']?$v['age_sum']/$v['age_count']:null;
                unset($v['age_sum'],$v['age_count']);
            }
            unset($v);
            $summary[$kind]=$values;
        }
        return $summary;
    }
}
