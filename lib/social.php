<?php
declare(strict_types=1);
function socialFields(): string {
    $uid=(int)(user()['id']??0);
    return '(SELECT COUNT(*) FROM project_likes pl WHERE pl.project_id=p.id) AS like_count,(SELECT COUNT(*) FROM project_comments pc WHERE pc.project_id=p.id AND pc.deleted=0) AS comment_count,(SELECT COUNT(*) FROM project_likes pl WHERE pl.project_id=p.id AND pl.user_id='.$uid.') AS liked,';
}
function socialSummary(int $pid,int $uid): array {
    $r=one('SELECT (SELECT COUNT(*) FROM project_likes WHERE project_id=?) AS like_count,(SELECT COUNT(*) FROM project_comments WHERE project_id=? AND deleted=0) AS comment_count,(SELECT COUNT(*) FROM project_likes WHERE project_id=? AND user_id=?) AS liked',[$pid,$pid,$pid,$uid]);
    return ['like_count'=>(int)$r['like_count'],'comment_count'=>(int)$r['comment_count'],'liked'=>(bool)$r['liked']];
}
function friendship(int $a,int $b): ?array {return one('SELECT * FROM friendships WHERE user_low=? AND user_high=?',[min($a,$b),max($a,$b)]);}
function friendsList(int $uid): array {
    $rows=all("SELECT f.*,u.id AS person_id,u.name,u.bio,u.skills FROM friendships f JOIN users u ON u.id=CASE WHEN f.user_low=? THEN f.user_high ELSE f.user_low END WHERE f.user_low=? OR f.user_high=? ORDER BY f.updated_at DESC,f.id DESC",[$uid,$uid,$uid]);
    $out=['friends'=>[],'incoming'=>[],'outgoing'=>[]];
    foreach($rows as $r){$person=['id'=>(int)$r['person_id'],'name'=>$r['name'],'bio'=>$r['bio'],'skills'=>$r['skills'],'request_id'=>(int)$r['id']];if($r['status']==='accepted')$out['friends'][]=$person;elseif($r['status']==='pending')$out[(int)$r['recipient_id']===$uid?'incoming':'outgoing'][]=$person;}
    return $out;
}
function socialDispatch(string $action,array $d,array $u): array {
    $uid=(int)$u['id'];
    if($action==='like'){$pid=intId($d['project_id']??0);project($pid,true);if(!empty($d['enabled']))insertIgnore('project_likes',['project_id'=>$pid,'user_id'=>$uid,'created_at'=>now()]);else query('DELETE FROM project_likes WHERE project_id=? AND user_id=?',[$pid,$uid]);return socialSummary($pid,$uid);}
    if($action==='comment_save'){
      rateLimit('discussion',(string)$uid,30,900);$pid=intId($d['project_id']??0);$p=project($pid,true);$body=str($d,'body',1,2000);$key=str($d,'client_key',16,64);$parent=empty($d['parent_id'])?null:intId($d['parent_id']);
      if($parent){$row=one('SELECT id,parent_id FROM project_comments WHERE id=? AND project_id=?',[$parent,$pid]);if(!$row)throw new AppError('Жауап берілетін пікір бұл жобаға тиесілі емес.');$parent=$row['parent_id']?(int)$row['parent_id']:(int)$row['id'];}
      $prior=one('SELECT id,project_id,body,parent_id FROM project_comments WHERE user_id=? AND client_key=?',[$uid,$key]);
      if($prior){if((int)$prior['project_id']!==$pid||$prior['body']!==$body||(int)$prior['parent_id']!==(int)$parent)throw new AppError('Бұл сұрау бұрын басқа пікір үшін қолданылған.',409);return ['id'=>(int)$prior['id'],'xp_awarded'=>0]+socialSummary($pid,$uid);}
      $r=transaction(function()use($pid,$uid,$key,$body,$parent,$p){query('INSERT INTO project_comments(project_id,user_id,parent_id,client_key,body,created_at) VALUES(?,?,?,?,?,?)',[$pid,$uid,$parent,$key,$body,now()]);$id=(int)db()->lastInsertId();$xp=(int)$p['user_id']===$uid?0:award($uid,'comment:'.$pid,20);return ['id'=>$id,'xp_awarded'=>$xp];});return $r+socialSummary($pid,$uid);
    }
    if($action==='comment_delete'){$id=intId($d['id']??0);$r=one('SELECT c.*,p.user_id AS project_owner FROM project_comments c JOIN projects p ON p.id=c.project_id WHERE c.id=?',[$id]);if(!$r)throw new AppError('Пікір табылмады.',404);if((int)$r['user_id']!==$uid&&(int)$r['project_owner']!==$uid&&$u['role']!=='admin')throw new AppError('Пікірді жоюға рұқсат жоқ.',403);query("UPDATE project_comments SET deleted=1,body='' WHERE id=?",[$id]);return ['ok'=>true]+socialSummary((int)$r['project_id'],$uid);}
    if($action==='friend_send'){
      rateLimit('friends',(string)$uid,20,3600);$target=intId($d['user_id']??0);if($target===$uid||!one('SELECT id FROM users WHERE id=?',[$target]))throw new AppError('Басқа қатысушыны таңдаңыз.');
      transaction(function()use($uid,$target){$r=friendship($uid,$target);if($r&&$r['status']==='accepted')return;if($r&&$r['status']==='pending'){if((int)$r['recipient_id']===$uid)throw new AppError('Бұл адам сұрау жіберген. Достар бөлімінен қабылдаңыз.',409);return;}
        if($r)query("UPDATE friendships SET requester_id=?,recipient_id=?,status='pending',updated_at=? WHERE id=?",[$uid,$target,now(),$r['id']]);else query('INSERT INTO friendships(user_low,user_high,requester_id,recipient_id,status,created_at,updated_at) VALUES(?,?,?,?,?,?,?)',[min($uid,$target),max($uid,$target),$uid,$target,'pending',now(),now()]);});return friendsList($uid);
    }
    if($action==='friend_respond'){$id=intId($d['request_id']??0);$choice=enumValue($d,'choice',['accept','reject']);$r=one("SELECT * FROM friendships WHERE id=? AND recipient_id=? AND status='pending'",[$id,$uid]);if(!$r)throw new AppError('Бұл сұрауды өзгертуге рұқсат жоқ.',403);query('UPDATE friendships SET status=?,updated_at=? WHERE id=? AND recipient_id=? AND status=?',[$choice==='accept'?'accepted':'rejected',now(),$id,$uid,'pending']);return friendsList($uid);}
    if($action==='friend_cancel'){$id=intId($d['request_id']??0);query("DELETE FROM friendships WHERE id=? AND requester_id=? AND status='pending'",[$id,$uid]);return friendsList($uid);}
    if($action==='friend_remove'){$target=intId($d['user_id']??0);query("DELETE FROM friendships WHERE user_low=? AND user_high=? AND status='accepted'",[min($uid,$target),max($uid,$target)]);return friendsList($uid);}
    if($action==='group_update'){
      $cid=intId($d['conversation_id']??0);$c=membership($cid,$uid);if($c['kind']!=='group'||(int)$c['owner_id']!==$uid)throw new AppError('Тек топ иесі баптауды өзгертеді.',403);
      $name=str($d,'name',2,100);$owner=empty($d['owner_id'])?$uid:intId($d['owner_id']);if(!one('SELECT user_id FROM conversation_members WHERE conversation_id=? AND user_id=?',[$cid,$owner]))throw new AppError('Жаңа иесі топ мүшесі болуы керек.');query('UPDATE conversations SET name=?,owner_id=? WHERE id=?',[$name,$owner,$cid]);return ['ok'=>true];
    }
    if($action==='group_leave'){$cid=intId($d['conversation_id']??0);$c=membership($cid,$uid);if($c['kind']!=='group')throw new AppError('Жеке диалогтан шығу қарастырылмаған.');if((int)$c['owner_id']===$uid)throw new AppError('Шығар алдында топ иелігін басқа мүшеге беріңіз.');query('DELETE FROM conversation_members WHERE conversation_id=? AND user_id=?',[$cid,$uid]);return ['ok'=>true];}
    throw new AppError('Әрекет табылмады.',404);
}
function discussion(int $pid,array $params): array {
    $p=project($pid,true);$before=max(0,(int)($params['before']??0));$after=max(0,(int)($params['after']??0));$values=[$pid];$extra='';if($before){$extra=' AND c.id<?';$values[]=$before;}elseif($after){$extra=' AND c.id>?';$values[]=$after;}
    $rows=all('SELECT c.id,c.project_id,c.user_id,c.parent_id,c.body,c.deleted,c.created_at,u.name AS author,(SELECT a.id FROM audio_assets a WHERE a.comment_id=c.id) AS audio_id FROM project_comments c JOIN users u ON u.id=c.user_id WHERE c.project_id=?'.$extra.' ORDER BY c.id '.($after&&!$before?'ASC':'DESC').' LIMIT 100',$values);if(!$after||$before)$rows=array_reverse($rows);
    $first=$rows?(int)$rows[0]['id']:0;return ['items'=>$rows,'has_older'=>$first>0&&one('SELECT id FROM project_comments WHERE project_id=? AND id<? LIMIT 1',[$pid,$first])!==null,'project_owner'=>(int)$p['user_id']]+socialSummary($pid,(int)(user()['id']??0));
}
