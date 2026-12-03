<?php
declare(strict_types=1);
const MILESTONES=['Идея','Прототип','MVP','Алғашқы клиент','Төлем алды','Инвестиция алды'];
function preferences(int $uid): array {
    insertIgnore('user_preferences',['user_id'=>$uid,'language'=>'kk','interests'=>'','categories_json'=>'[]','last_signals_at'=>0]);
    $p=one('SELECT * FROM user_preferences WHERE user_id=?',[$uid]);$p['categories']=json_decode($p['categories_json'],true)?:[];unset($p['categories_json']);return $p;
}
function appNotify(int $uid,string $event,string $kind,array $payload,?int $actor=null): void {
    if($actor===$uid)return;
    insertIgnore('notifications',['user_id'=>$uid,'actor_id'=>$actor,'event_key'=>$event,'kind'=>$kind,'payload_json'=>json_encode($payload,JSON_UNESCAPED_UNICODE),'created_at'=>now()]);
}
function appSignals(int $uid,bool $force=false): void {
    $prefs=preferences($uid);if(!$force&&time()-(int)$prefs['last_signals_at']<300)return;
    query('UPDATE user_preferences SET last_signals_at=? WHERE user_id=?',[time(),$uid]);$w=challengeWeek();
    appNotify($uid,'challenge:'.$w['week_start'],'challenge',['title'=>$w['title'],'week_start'=>$w['week_start']]);
    $ranked=all('SELECT p.id,p.title,p.user_id,AVG((r.innovation+r.impact+r.feasibility+r.presentation)/4.0) AS score,COUNT(r.id) AS n FROM projects p JOIN reviews r ON r.project_id=p.id WHERE p.deleted=0 AND p.hidden=0 GROUP BY p.id,p.title,p.user_id ORDER BY score DESC,n DESC,p.id ASC LIMIT 500');
    foreach($ranked as $i=>$p){if((int)$p['user_id']!==$uid)continue;$rank=$i+1;$old=one('SELECT last_rank FROM rank_snapshots WHERE user_id=? AND project_id=?',[$uid,$p['id']]);if($old&&(int)$old['last_rank']>$rank)appNotify($uid,'rank:'.$p['id'].':'.(int)$old['last_rank'].':'.$rank.':'.gmdate('Y-m-d'),'rank',['project_id'=>(int)$p['id'],'title'=>$p['title'],'from'=>(int)$old['last_rank'],'to'=>$rank]);if($old)query('UPDATE rank_snapshots SET last_rank=? WHERE user_id=? AND project_id=?',[$rank,$uid,$p['id']]);else query('INSERT INTO rank_snapshots(user_id,project_id,last_rank) VALUES(?,?,?)',[$uid,$p['id'],$rank]);}
}
function notificationList(int $uid,array $params=[]): array {
    appSignals($uid);$before=max(0,(int)($params['before']??0));$values=[$uid];$extra='';if($before){$extra=' AND n.id<?';$values[]=$before;}
    $rows=all('SELECT n.*,u.name AS actor FROM notifications n LEFT JOIN users u ON u.id=n.actor_id WHERE n.user_id=?'.$extra.' ORDER BY n.id DESC LIMIT 40',$values);
    foreach($rows as &$r){$r['id']=(int)$r['id'];$r['payload']=json_decode($r['payload_json'],true)?:[];unset($r['payload_json'],$r['event_key']);}
    return ['items'=>$rows,'unread'=>(int)one('SELECT COUNT(*) AS n FROM notifications WHERE user_id=? AND read_at IS NULL',[$uid])['n'],'has_more'=>count($rows)===40];
}
function projectMetadata(array $p): array {
    $step=['Идея'=>1,'Прототип'=>2,'MVP'=>3,'Іске қосылған'=>3][$p['stage']]??1;
    insertIgnore('project_meta',['project_id'=>$p['id'],'progress_step'=>$step,'cofounder_json'=>'{}','cofounder_hash'=>'','updated_at'=>now()]);
    $m=one('SELECT * FROM project_meta WHERE project_id=?',[$p['id']]);$plan=json_decode($m['cofounder_json'],true)?:null;
    return ['step'=>(int)$m['progress_step'],'milestones'=>MILESTONES,'participants'=>1+(int)one('SELECT COUNT(*) AS n FROM project_members WHERE project_id=? AND user_id<>?',[$p['id'],$p['user_id']])['n'],'members'=>all('SELECT u.id,u.name,u.skills FROM project_members pm JOIN users u ON u.id=pm.user_id WHERE pm.project_id=?',[$p['id']]),'cofounder'=>$plan,'cofounder_stale'=>$plan&&$m['cofounder_hash']!==projectHash($p),'updated_at'=>$m['updated_at']];
}
function projectHash(array $p): string {return hash('sha256',json_encode([$p['title'],$p['description'],$p['category'],$p['stage']],JSON_UNESCAPED_UNICODE));}
function matchTokens(string $value): array {
    $value=mb_strtolower($value);$groups=[['frontend','react','javascript','html','css','фронтенд'],['design','designer','figma','ux','ui','дизайн','дизайнер'],['python','django','flask','fastapi'],['ai','ml','жасанды','интеллект','искусственный'],['экология','eco','green','жасыл']];
    $tokens=preg_split('/[^\p{L}\p{N}]+/u',$value,-1,PREG_SPLIT_NO_EMPTY)?:[];
    foreach($groups as $i=>$group)if(array_intersect($tokens,$group))$tokens[]='skillgroup'.$i;
    return array_values(array_unique(array_filter($tokens,fn($t)=>mb_strlen($t)>1)));
}
function overlap(array $a,array $b): int {return count(array_intersect($a,$b));}
function smartMatches(int $uid): array {
    $u=one('SELECT name,skills,bio FROM users WHERE id=?',[$uid]);$prefs=preferences($uid);$skills=matchTokens($u['skills']);$interest=matchTokens($prefs['interests'].' '.$u['bio']);$dirs=$prefs['categories'];$own=all('SELECT category,seeking FROM projects WHERE user_id=? AND deleted=0',[$uid]);$needs=[];foreach($own as $p){$dirs[]=$p['category'];$needs=array_merge($needs,matchTokens($p['seeking']));}
    $activity=all('SELECT p.category FROM projects p WHERE p.deleted=0 AND (p.id IN (SELECT project_id FROM favorites WHERE user_id=?) OR p.id IN (SELECT project_id FROM saved_later WHERE user_id=?))',[$uid,$uid]);foreach($activity as $p)$dirs[]=$p['category'];$dirs=array_unique($dirs);
    $rows=all('SELECT p.*,u.name AS author,'.socialFields().'(SELECT COUNT(*) FROM reviews r WHERE r.project_id=p.id) AS review_count,(SELECT AVG((r.innovation+r.impact+r.feasibility+r.presentation)/4.0) FROM reviews r WHERE r.project_id=p.id) AS score FROM projects p JOIN users u ON u.id=p.user_id WHERE p.user_id<>? AND p.deleted=0 AND p.hidden=0 ORDER BY p.id DESC LIMIT 200',[$uid]);
    foreach($rows as &$p){$skillFit=overlap($skills,matchTokens($p['seeking']));$direction=in_array($p['category'],$dirs,true);$interestFit=overlap($interest,matchTokens($p['title'].' '.$p['description'].' '.$p['tags']));$p['match_score']=$skillFit*5+($direction?3:0)+$interestFit*2;$p['match_reasons']=array_values(array_filter([$skillFit?'skills':null,$direction?'direction':null,$interestFit?'interests':null]));$p=projectSummary($p);}
    unset($p);usort($rows,fn($a,$b)=>$b['match_score']<=>$a['match_score']?:$b['id']<=>$a['id']);
    $people=all('SELECT u.id,u.name,u.skills,u.bio,pr.interests,pr.categories_json FROM users u LEFT JOIN user_preferences pr ON pr.user_id=u.id WHERE u.id<>? ORDER BY u.id DESC LIMIT 300',[$uid]);
    foreach($people as &$person){$fit=overlap($needs,matchTokens($person['skills']));$shared=overlap($interest,matchTokens(($person['interests']??'').' '.$person['bio']));$direction=count(array_intersect($dirs,json_decode($person['categories_json']??'[]',true)?:[]));$person['match_score']=$fit*5+$shared*2+$direction*3;$person['match_reasons']=array_values(array_filter([$fit?'skills':null,$shared?'interests':null,$direction?'direction':null]));unset($person['interests'],$person['categories_json']);}
    unset($person);usort($people,fn($a,$b)=>$b['match_score']<=>$a['match_score']?:$b['id']<=>$a['id']);
    return ['mode'=>'rules','projects'=>array_slice($rows,0,6),'teams'=>array_slice(array_values(array_filter($rows,fn($p)=>$p['seeking']!=='')),0,6),'people'=>array_slice($people,0,8),'cold_start'=>!$skills&&!$interest&&!$dirs];
}
function dashboard(int $uid): array {
    $match=smartMatches($uid);$incoming=all("SELECT c.id,c.project_id,c.body,c.created_at,u.name AS author,p.title,'discussion' AS kind FROM project_comments c JOIN projects p ON p.id=c.project_id JOIN users u ON u.id=c.user_id WHERE p.user_id=? AND c.user_id<>? AND c.deleted=0 AND p.deleted=0 ORDER BY c.id DESC LIMIT 8",[$uid,$uid]);
    $rated=all("SELECT r.id,r.project_id,r.comment AS body,r.created_at,u.name AS author,p.title,'review' AS kind FROM reviews r JOIN projects p ON p.id=r.project_id JOIN users u ON u.id=r.user_id WHERE p.user_id=? AND p.deleted=0 ORDER BY r.id DESC LIMIT 8",[$uid]);$comments=[...$incoming,...$rated];usort($comments,fn($a,$b)=>strcmp($b['created_at'],$a['created_at']));
    $convos=baseReads('conversations')['items'];$unread=array_values(array_filter($convos,fn($c)=>(int)$c['unread']>0));
    return ['me'=>array_merge(user(),xpProfile($uid)),'projects'=>array_map('projectSummary',all('SELECT p.*,u.name AS author,'.socialFields().'p.id AS ref FROM projects p JOIN users u ON u.id=p.user_id WHERE p.user_id=? AND p.deleted=0 ORDER BY p.id DESC LIMIT 6',[$uid])),'comments'=>array_slice($comments,0,10),'messages'=>array_slice($unread,0,6),'matches'=>$match,'notifications'=>notificationList($uid),'events'=>calendarEvents($uid,[])];
}
function calendarEvents(int $uid,array $params): array {
    $from=(string)($params['from']??gmdate('Y-m-01 00:00:00'));$to=(string)($params['to']??gmdate('Y-m-d H:i:s',time()+100*86400));if(strlen($from)>30||strlen($to)>30)throw new AppError('Күн пішімі қате.');
    return all('SELECT e.*,p.title AS project_title FROM calendar_events e JOIN projects p ON p.id=e.project_id WHERE p.deleted=0 AND (p.user_id=? OR e.project_id IN (SELECT project_id FROM project_members WHERE user_id=?)) AND e.starts_at>=? AND e.starts_at<? ORDER BY e.starts_at,e.id LIMIT 300',[$uid,$uid,$from,$to]);
}
function dateUTC(string $date): string {if(!preg_match('/(?:Z|[+-]\d{2}:\d{2})$/',$date))throw new AppError('Уақыт белдеуін көрсетіңіз.');try{return (new DateTimeImmutable($date))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');}catch(Throwable $e){throw new AppError('Күн жарамсыз.');}}
function cofounderPrompt(): string {return 'Return a JSON object in Kazakh with business_names:string[], logo_ideas:string[], swot:{strengths:string[],weaknesses:string[],opportunities:string[],threats:string[]}, revenue_model:string[], marketing_plan:string[], pitch:string. Do not claim to have validated a market or created a real logo.';}
function cofounderPlan(array $p): array {
    try{$r=aiJSON(['title'=>$p['title'],'description'=>$p['description'],'category'=>$p['category']],'cofounder');if($r){$out=['mode'=>'ai','label'=>'AI Co-Founder','pitch'=>str($r,'pitch',20,3000)];foreach(['business_names','logo_ideas','revenue_model','marketing_plan'] as $k)$out[$k]=cleanList($r[$k]??null);foreach(['strengths','weaknesses','opportunities','threats'] as $k)$out['swot'][$k]=cleanList($r['swot'][$k]??null);return $out;}}catch(Throwable $e){}
    $m=fallbackMentor($p);return ['mode'=>'rules','label'=>'Ережелік жоспар — AI қосылмаған','business_names'=>[$p['title'],$p['title'].' Lab',$p['title'].' Community'],'logo_ideas'=>['Атау инициалдары мен өсу бағытын бейнелейтін қарапайым белгі.','Бір түсті, кіші өлшемде де оқылатын геометриялық логотип концепциясы.'],'swot'=>$m['swot'],'revenue_model'=>$m['monetization'],'marketing_plan'=>['Бір нақты аудитория сегментін таңдаңыз; 10 сұхбат өткізіңіз.','Кампуста 5–10 пайдаланушымен шағын пилот жасаңыз.','Қысқа демо мен нақты кері байланыс жариялаңыз.','Тіркелу және қайта оралу көрсеткіштерін аптасына бір рет өлшеңіз.'],'pitch'=>'Біздің «'.$p['title'].'» жобасы '.$p['category'].' бағытына арналған. Бастапқы шешіміміз: '.mb_substr($p['description'],0,600).' Келесі қадам — пайдаланушылармен мәселені тексеру және бір негізгі функциясы бар MVP сынау. Біз пилоттық қатысушылар мен кері байланыс іздейміз.'];
}
function smartDispatch(string $action,array $d,array $u): array {
    $uid=(int)$u['id'];
    if($action==='preferences_save'){$lang=enumValue($d,'language',['kk','ru','en']);$categories=$d['categories']??[];if(!is_array($categories)||array_diff($categories,['IT және AI','Білім беру','Экология','Денсаулық','Әлеуметтік жоба','Бизнес']))throw new AppError('Бағыттар қате.');preferences($uid);query('UPDATE user_preferences SET language=?,interests=?,categories_json=? WHERE user_id=?',[$lang,str($d,'interests',0,500),json_encode(array_values(array_unique($categories)),JSON_UNESCAPED_UNICODE),$uid]);return preferences($uid);}
    if($action==='notification_read'){if(!empty($d['all']))query('UPDATE notifications SET read_at=? WHERE user_id=? AND read_at IS NULL',[now(),$uid]);else query('UPDATE notifications SET read_at=? WHERE id=? AND user_id=?',[now(),intId($d['id']??0),$uid]);return notificationList($uid);}
    if($action==='later_save'){$pid=intId($d['project_id']??0);project($pid,true);$kind=enumValue($d,'kind',['read','watch','explore']);if(!empty($d['enabled']))insertIgnore('saved_later',['user_id'=>$uid,'project_id'=>$pid,'kind'=>$kind,'created_at'=>now()]);else query('DELETE FROM saved_later WHERE user_id=? AND project_id=? AND kind=?',[$uid,$pid,$kind]);return ['ok'=>true];}
    if($action==='progress_save'){$p=ownProject(intId($d['project_id']??0),$u);$step=filter_var($d['step']??null,FILTER_VALIDATE_INT);if($step===false||$step<0||$step>6)throw new AppError('Прогресс 0–6 аралығында болсын.');projectMetadata($p);query('UPDATE project_meta SET progress_step=?,updated_at=? WHERE project_id=?',[$step,now(),$p['id']]);return projectMetadata($p);}
    if($action==='project_member'){$p=ownProject(intId($d['project_id']??0),$u);$target=intId($d['user_id']??0);if($target===(int)$p['user_id'])throw new AppError('Жоба авторы әрдайым қатысушы.');if(!one('SELECT id FROM users WHERE id=?',[$target]))throw new AppError('Қатысушы табылмады.');if(($d['operation']??'add')==='remove')query('DELETE FROM project_members WHERE project_id=? AND user_id=?',[$p['id'],$target]);else insertIgnore('project_members',['project_id'=>$p['id'],'user_id'=>$target,'created_at'=>now()]);return projectMetadata($p);}
    if($action==='cofounder'){$p=ownProject(intId($d['project_id']??0),$u);rateLimit('ai',(string)$uid,5,3600);projectMetadata($p);$plan=cofounderPlan($p);query('UPDATE project_meta SET cofounder_json=?,cofounder_hash=?,updated_at=? WHERE project_id=?',[json_encode($plan,JSON_UNESCAPED_UNICODE),projectHash($p),now(),$p['id']]);return ['plan'=>$plan];}
    if($action==='calendar_save'){$p=ownProject(intId($d['project_id']??0),$u);$start=dateUTC(str($d,'starts_at',20,40));$end=empty($d['ends_at'])?null:dateUTC(str($d,'ends_at',20,40));if($end&&$end<$start)throw new AppError('Аяқталу уақыты басталуынан ерте.');$values=[$p['id'],str($d,'title',2,150),enumValue($d,'kind',['deadline','meeting','demo']),$start,$end,str($d,'description',0,1500)];if(!empty($d['id'])){$id=intId($d['id']);if(!one('SELECT e.id FROM calendar_events e JOIN projects p ON p.id=e.project_id WHERE e.id=? AND p.user_id=?',[$id,$uid]))throw new AppError('Өзгертуге рұқсат жоқ.',403);query('UPDATE calendar_events SET project_id=?,title=?,kind=?,starts_at=?,ends_at=?,description=? WHERE id=?',[...$values,$id]);}else{query('INSERT INTO calendar_events(user_id,project_id,title,kind,starts_at,ends_at,description,created_at) VALUES(?,?,?,?,?,?,?,?)',[$uid,...$values,now()]);$id=(int)db()->lastInsertId();}return ['id'=>$id];}
    if($action==='calendar_delete'){$id=intId($d['id']??0);$e=one('SELECT e.id,p.user_id FROM calendar_events e JOIN projects p ON p.id=e.project_id WHERE e.id=?',[$id]);if(!$e||(int)$e['user_id']!==$uid)throw new AppError('Жоюға рұқсат жоқ.',403);query('DELETE FROM calendar_events WHERE id=?',[$id]);return ['ok'=>true];}
    if($action==='lesson_complete'){$key=enumValue($d,'lesson_key',['startup','mvp','pitch','investor']);if(!empty($d['completed']))insertIgnore('lesson_progress',['user_id'=>$uid,'lesson_key'=>$key,'completed_at'=>now()]);else query('DELETE FROM lesson_progress WHERE user_id=? AND lesson_key=?',[$uid,$key]);return ['ok'=>true];}
    if(in_array($action,['audio_upload','voice_send'],true))return voiceDispatch($action,$d,$u);
    throw new AppError('Әрекет табылмады.',404);
}
function smartReads(string $action): array {
    if($action==='project_meta'){$p=project(intId($_GET['project_id']??0),true);return projectMetadata($p);}
    if($action==='compare'){$raw=explode(',',(string)($_GET['ids']??''));if(count($raw)!==2)throw new AppError('Салыстыру үшін екі жоба таңдаңыз.');$out=[];foreach(array_unique(array_map('intId',$raw)) as $id){$p=baseReadsForProject($id);$out[]=array_merge($p,projectMetadata($p));}if(count($out)!==2)throw new AppError('Екі бөлек жоба қажет.');return ['items'=>$out];}
    if($action==='global_search')return globalSearch((string)($_GET['q']??''));
    $u=requireUser();$uid=(int)$u['id'];
    if($action==='dashboard')return dashboard($uid);
    if($action==='matches')return smartMatches($uid);
    if($action==='preferences')return preferences($uid);
    if($action==='notifications')return notificationList($uid,$_GET);
    if($action==='calendar')return ['items'=>calendarEvents($uid,$_GET)];
    if($action==='lessons')return ['completed'=>array_column(all('SELECT lesson_key FROM lesson_progress WHERE user_id=?',[$uid]),'lesson_key')];
    if($action==='later'){$kind=enumValue($_GET,'kind',['read','watch','explore']);return ['items'=>array_map('projectSummary',all('SELECT p.*,u.name AS author,'.socialFields().'(SELECT COUNT(*) FROM reviews r WHERE r.project_id=p.id) AS review_count,(SELECT AVG((r.innovation+r.impact+r.feasibility+r.presentation)/4.0) FROM reviews r WHERE r.project_id=p.id) AS score FROM saved_later s JOIN projects p ON p.id=s.project_id JOIN users u ON u.id=p.user_id WHERE s.user_id=? AND s.kind=? AND p.deleted=0 AND p.hidden=0 ORDER BY s.created_at DESC,p.id DESC',[$uid,$kind]))];}
    throw new AppError('Бет табылмады.',404);
}
function baseReadsForProject(int $id): array {$prior=$_GET;$_GET=['id'=>$id];try{return baseReads('project');}finally{$_GET=$prior;}}
function globalSearch(string $q): array {
    $q=trim($q);if(mb_strlen($q)<2||mb_strlen($q)>100)return ['projects'=>[],'people'=>[],'chats'=>[],'comments'=>[]];$term='%'.$q.'%';$uid=(int)(user()['id']??0);
    $projects=all('SELECT p.id,p.title,p.category FROM projects p WHERE p.deleted=0 AND (p.hidden=0 OR p.user_id=?) AND (p.title LIKE ? OR p.description LIKE ? OR p.tags LIKE ?) ORDER BY p.id DESC LIMIT 10',[$uid,$term,$term,$term]);
    $comments=all('SELECT c.id,c.project_id,c.body,u.name AS author,p.title FROM project_comments c JOIN projects p ON p.id=c.project_id JOIN users u ON u.id=c.user_id WHERE c.deleted=0 AND p.deleted=0 AND (p.hidden=0 OR p.user_id=?) AND c.body LIKE ? ORDER BY c.id DESC LIMIT 10',[$uid,$term]);
    $people=$uid?all('SELECT id,name,skills FROM users WHERE (name LIKE ? OR skills LIKE ?) ORDER BY id DESC LIMIT 10',[$term,$term]):[];
    $chats=$uid?all('SELECT x.id,x.conversation_id,x.body,c.name,c.kind,u.name AS sender FROM messages x JOIN conversation_members m ON m.conversation_id=x.conversation_id AND m.user_id=? JOIN conversations c ON c.id=x.conversation_id JOIN users u ON u.id=x.user_id WHERE x.body LIKE ? OR c.name LIKE ? ORDER BY x.id DESC LIMIT 10',[$uid,$term,$term]):[];
    return ['projects'=>$projects,'people'=>$people,'chats'=>$chats,'comments'=>$comments];
}
function smartAfter(string $action,array $d,array $result,?array $actor): void {
    if(!$actor)return;$uid=(int)$actor['id'];
    if(in_array($action,['like','comment_save','review_save'],true)){$pid=(int)($d['project_id']??0);$p=one('SELECT title,user_id FROM projects WHERE id=?',[$pid]);if(!$p)return;if($action==='like'&&!empty($d['enabled']))appNotify((int)$p['user_id'],'like:'.$pid.':'.$uid,'like',['project_id'=>$pid,'title'=>$p['title']],$uid);if($action==='comment_save')appNotify((int)$p['user_id'],'comment:'.$result['id'],'comment',['project_id'=>$pid,'title'=>$p['title'],'comment_id'=>$result['id']],$uid);if($action==='review_save')appNotify((int)$p['user_id'],'review:'.$pid.':'.$uid,'review',['project_id'=>$pid,'title'=>$p['title']],$uid);}
    if($action==='friend_send'){$f=friendship($uid,(int)$d['user_id']);if($f&&$f['status']==='pending'&&(int)$f['requester_id']===$uid)appNotify((int)$f['recipient_id'],'friend:'.$f['id'].':'.$f['updated_at'],'friend',['request_id'=>(int)$f['id']],$uid);}
    if($action==='message_send'){$m=one('SELECT id,conversation_id FROM messages WHERE user_id=? AND client_key=?',[$uid,$d['client_key']]);if($m)foreach(all('SELECT user_id FROM conversation_members WHERE conversation_id=?',[$m['conversation_id']]) as $member)appNotify((int)$member['user_id'],'message:'.$m['id'],'message',['conversation_id'=>(int)$m['conversation_id']],$uid);}
}
function dispatch(string $action,array $d): array {
    $smart=['preferences_save','notification_read','later_save','progress_save','project_member','cofounder','calendar_save','calendar_delete','lesson_complete','audio_upload','voice_send'];
    if(in_array($action,$smart,true))return smartDispatch($action,$d,requireUser());
    $actor=user();$result=baseDispatch($action,$d);try{smartAfter($action,$d,$result,$actor);}catch(Throwable $e){error_log('Orleu notification: '.$e->getMessage());}return $result;
}
function reads(string $action): array {return in_array($action,['dashboard','matches','preferences','notifications','calendar','lessons','later','project_meta','compare','global_search'],true)?smartReads($action):baseReads($action);}
function bootstrap(): array {$b=baseBootstrap();if($b['me'])$b['preferences']=preferences((int)$b['me']['id']);return $b;}
