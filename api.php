<?php
declare(strict_types=1);
require __DIR__.'/lib/core.php';
require __DIR__.'/lib/mentor.php';
require __DIR__.'/lib/social.php';
require __DIR__.'/lib/smart.php';
require __DIR__.'/lib/voice.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
function response($data,int $code=200): void {http_response_code($code);echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);exit;}
function projectSummary(array $p): array {foreach(['id','user_id','hidden','deleted','review_count'] as $k)if(isset($p[$k]))$p[$k]=(int)$p[$k];if(isset($p['score']))$p['score']=$p['score']===null?null:round((float)$p['score'],2);$p['mentor']=json_decode($p['mentor_json']??'{}',true);foreach(['like_count','comment_count'] as $key)$p[$key]=(int)($p[$key]??0);$p['liked']=!empty($p['liked']);unset($p['mentor_json'],$p['client_key']);return $p;}
function projectList(array $filters=[]): array {
    $where=['p.deleted=0','p.hidden=0'];$params=[];
    if(!empty($filters['q'])){$q='%'.mb_substr((string)$filters['q'],0,100).'%';$where[]='(p.title LIKE ? OR p.description LIKE ? OR p.tags LIKE ? OR u.name LIKE ? OR p.seeking LIKE ?)';array_push($params,$q,$q,$q,$q,$q);}
    foreach(['category','stage'] as $key)if(!empty($filters[$key])){$where[]='p.'.$key.'=?';$params[]=mb_substr((string)$filters[$key],0,60);}
    if(!empty($filters['kind'])){if($filters['kind']==='team')$where[]="p.seeking<>''";if($filters['kind']==='market')$where[]="p.market_kind<>''";if($filters['kind']==='demo')$where[]="(p.demo_video<>'' OR p.pitch_url<>'' OR p.slides_url<>'')";}
    $offset=max(0,min(100000,(int)($filters['offset']??0)));$limit=60;
    $order=($filters['sort']??'')==='rating'?'score DESC,p.id DESC':'p.id DESC';
    $total=(int)one('SELECT COUNT(*) AS n FROM projects p JOIN users u ON u.id=p.user_id WHERE '.implode(' AND ',$where),$params)['n'];
    $rows=all('SELECT p.*,u.name AS author,'.socialFields().'(SELECT COUNT(*) FROM reviews r WHERE r.project_id=p.id) AS review_count,(SELECT AVG((r.innovation+r.impact+r.feasibility+r.presentation)/4.0) FROM reviews r WHERE r.project_id=p.id) AS score FROM projects p JOIN users u ON u.id=p.user_id WHERE '.implode(' AND ',$where).' ORDER BY '.$order.' LIMIT '.$limit.' OFFSET '.$offset,$params);
    return ['items'=>array_map('projectSummary',$rows),'total'=>$total,'has_more'=>$offset+count($rows)<$total];
}
function baseBootstrap(): array {
    $u=user();$me=$u?array_merge($u,xpProfile((int)$u['id'])):null;
    $stats=one('SELECT COUNT(*) AS projects,COUNT(DISTINCT user_id) AS founders FROM projects WHERE deleted=0 AND hidden=0');
    $stats['reviews']=(int)one('SELECT COUNT(*) AS n FROM reviews r JOIN projects p ON p.id=r.project_id WHERE p.deleted=0 AND p.hidden=0')['n'];
    $stats['reviews']+=(int)one('SELECT COUNT(*) AS n FROM project_comments c JOIN projects p ON p.id=c.project_id WHERE p.deleted=0 AND p.hidden=0 AND c.deleted=0')['n'];
    $stats['members']=(int)one('SELECT COUNT(*) AS n FROM users')['n'];
    $ranked=all('SELECT p.id,p.title,p.user_id,u.name AS author,COUNT(r.id) AS review_count,AVG((r.innovation+r.impact+r.feasibility+r.presentation)/4.0) AS score FROM projects p JOIN users u ON u.id=p.user_id JOIN reviews r ON r.project_id=p.id WHERE p.deleted=0 AND p.hidden=0 GROUP BY p.id,p.title,p.user_id,u.name ORDER BY score DESC,review_count DESC,p.id ASC LIMIT 10');
    return ['csrf'=>$_SESSION['csrf'],'me'=>$me,'ai_enabled'=>!empty(config()['ai_api_key'])&&!empty(config()['ai_model']),'stats'=>$stats,'projects'=>projectList(),'ranking'=>$ranked,'favorites'=>$u?array_map('intval',array_column(all('SELECT project_id FROM favorites WHERE user_id=?',[$u['id']]),'project_id')):[], 'my_projects'=>$u?array_map('projectSummary',all('SELECT p.*,u.name AS author,'.socialFields().'p.id AS project_ref FROM projects p JOIN users u ON u.id=p.user_id WHERE p.user_id=? AND p.deleted=0 ORDER BY p.id DESC',[$u['id']])):[]];
}
function baseDispatch(string $action,array $d): array {
    if($action==='bootstrap')return bootstrap();
    if($action==='register'){
      if(empty(config()['allow_registration']))throw new AppError('Тіркелу уақытша жабық.',403);
      rateLimit('register',$_SERVER['REMOTE_ADDR']??'local',5,3600);
      $name=str($d,'name',2,80);$email=mb_strtolower(str($d,'email',5,190));$password=str($d,'password',10,72);
      if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($password)>72)throw new AppError('Email не құпиясөз жарамсыз. Құпиясөз 10–72 байт болсын.');
      try{query('INSERT INTO users(name,email,password_hash,created_at) VALUES(?,?,?,?)',[$name,$email,password_hash($password,PASSWORD_DEFAULT),now()]);}catch(PDOException $e){if(in_array((string)$e->getCode(),['23000','23505']))throw new AppError('Бұл email тіркелген.',409);throw $e;}
      session_regenerate_id(true);$_SESSION['uid']=(int)db()->lastInsertId();$_SESSION['csrf']=bin2hex(random_bytes(32));return bootstrap();
    }
    if($action==='login'){
      rateLimit('login',($_SERVER['REMOTE_ADDR']??'local'),20,900);
      $email=mb_strtolower(str($d,'email',5,190));$password=str($d,'password',1,72);$u=one('SELECT * FROM users WHERE email=?',[$email]);
      if(!$u||!password_verify($password,$u['password_hash']))throw new AppError('Email немесе құпиясөз қате.',401);
      session_regenerate_id(true);$_SESSION['uid']=(int)$u['id'];$_SESSION['csrf']=bin2hex(random_bytes(32));return bootstrap();
    }
    $u=requireUser();$uid=(int)$u['id'];
    if(in_array($action,['like','comment_save','comment_delete','friend_send','friend_respond','friend_cancel','friend_remove','group_update','group_leave'],true))return socialDispatch($action,$d,$u);
    if($action==='logout'){$_SESSION=[];session_regenerate_id(true);$_SESSION['csrf']=bin2hex(random_bytes(32));return ['csrf'=>$_SESSION['csrf']];}
    if($action==='profile_save'){query('UPDATE users SET name=?,bio=?,skills=? WHERE id=?',[str($d,'name',2,80),str($d,'bio',0,500),str($d,'skills',0,500),$uid]);return bootstrap();}
    if($action==='project_save'){
      rateLimit('projects',(string)$uid,20,3600);
      $id=empty($d['id'])?null:intId($d['id']);$old=$id?ownProject($id,$u):null;
      $key=$old?$old['client_key']:str($d,'client_key',16,64);
      if(!$old&&($existing=one('SELECT id FROM projects WHERE user_id=? AND client_key=?',[$uid,$key])))return ['project_id'=>(int)$existing['id'],'duplicate'=>true];
      $p=['title'=>str($d,'title',3,100),'category'=>enumValue($d,'category',['IT және AI','Білім беру','Экология','Денсаулық','Әлеуметтік жоба','Бизнес']),'stage'=>enumValue($d,'stage',['Идея','Прототип','MVP','Іске қосылған']),'description'=>str($d,'description',30,5000),'tags'=>str($d,'tags',0,300),'image_url'=>webURL($d['image_url']??'',true),'url'=>webURL($d['url']??''),'demo_video'=>webURL($d['demo_video']??''),'pitch_url'=>webURL($d['pitch_url']??''),'slides_url'=>webURL($d['slides_url']??''),'seeking'=>str($d,'seeking',0,500),'market_kind'=>enumValue($d,'market_kind',['','join','partner','sale'])];
      $price=$d['price']??0;if(!is_numeric($price)||(float)$price<0||(float)$price>1000000000)throw new AppError('Баға жарамсыз.');$p['price']=round((float)$price,2);
      $analysisChanged=!$old||$old['title']!==$p['title']||$old['description']!==$p['description']||$old['category']!==$p['category']||$old['stage']!==$p['stage'];
      $p['mentor_json']=$analysisChanged?json_encode(fallbackMentor($p),JSON_UNESCAPED_UNICODE):$old['mentor_json'];
      $id=transaction(function()use($id,$uid,$key,$p){if($id){query('UPDATE projects SET '.implode(',',array_map(fn($k)=>$k.'=?',array_keys($p))).' WHERE id=?',[...array_values($p),$id]);return $id;}query('INSERT INTO projects(user_id,client_key,'.implode(',',array_keys($p)).',created_at) VALUES('.implode(',',array_fill(0,count($p)+3,'?')).')',[$uid,$key,...array_values($p),now()]);$new=(int)db()->lastInsertId();award($uid,'project:'.$new,100);return $new;});
      if($analysisChanged&&!empty(config()['ai_api_key'])&&!empty(config()['ai_model'])){try{rateLimit('ai',(string)$uid,5,3600);$p['mentor_json']=json_encode(mentor($p),JSON_UNESCAPED_UNICODE);query('UPDATE projects SET mentor_json=? WHERE id=?',[$p['mentor_json'],$id]);}catch(AppError $e){/* The project remains saved with an explicitly labelled rules analysis. */}}
      return ['project_id'=>$id,'mentor'=>json_decode($p['mentor_json'],true),'xp_awarded'=>$old?0:100];
    }
    if($action==='project_visibility'){$id=intId($d['id']??0);ownProject($id,$u);query('UPDATE projects SET hidden=? WHERE id=?',[!empty($d['hidden'])?1:0,$id]);return ['ok'=>true];}
    if($action==='project_delete'){$id=intId($d['id']??0);ownProject($id,$u);query('UPDATE projects SET deleted=1 WHERE id=?',[$id]);return ['ok'=>true];}
    if($action==='review_save'){
      rateLimit('reviews',(string)$uid,30,3600);$id=intId($d['project_id']??0);$p=project($id);
      if((int)$p['user_id']===$uid)throw new AppError('Өз жобаңызды бағалай алмайсыз.');
      $values=[];foreach(['innovation','impact','feasibility','presentation'] as $k){if(filter_var($d[$k]??null,FILTER_VALIDATE_INT)===false||(int)$d[$k]<1||(int)$d[$k]>10)throw new AppError('Бағалар 1–10 аралығында болсын.');$values[]=(int)$d[$k];}
      $comment=str($d,'comment',10,2000);
      try{$earned=transaction(function()use($id,$uid,$values,$comment){query('INSERT INTO reviews(project_id,user_id,innovation,impact,feasibility,presentation,comment,created_at) VALUES(?,?,?,?,?,?,?,?)',[$id,$uid,...$values,$comment,now()]);return award($uid,'comment:'.$id,20)+award($uid,'rating:'.$id,10);});}catch(PDOException $e){if(in_array((string)$e->getCode(),['23000','23505']))throw new AppError('Бұл жобаға пікір қалдырғансыз. Бір аккаунт бір рет бағалайды.',409);throw $e;}
      return ['ok'=>true,'xp_awarded'=>$earned];
    }
    if($action==='favorite'){$id=intId($d['id']??0);project($id);if(!empty($d['enabled']))insertIgnore('favorites',['user_id'=>$uid,'project_id'=>$id]);else query('DELETE FROM favorites WHERE user_id=? AND project_id=?',[$uid,$id]);return ['ok'=>true];}
    if($action==='mentor_refresh'){$id=intId($d['id']??0);$p=ownProject($id,$u);rateLimit('ai',(string)$uid,5,3600);$m=mentor($p);query('UPDATE projects SET mentor_json=? WHERE id=?',[json_encode($m,JSON_UNESCAPED_UNICODE),$id]);return ['mentor'=>$m];}
    if($action==='idea_generate'){rateLimit('ai',(string)$uid,5,3600);return generateIdea(str($d,'topic',0,300));}
    if($action==='challenge_join'){$id=intId($d['project_id']??0);$p=ownProject($id,$u);if((int)$p['user_id']!==$uid||$p['hidden'])throw new AppError('Өз жарияланған жобаңызды таңдаңыз.');$week=challengeWeek();if($p['category']!==$week['category'])throw new AppError('Апта бағыты: '.$week['category']);insertIgnore('challenge_entries',['week_start'=>$week['week_start'],'project_id'=>$id,'user_id'=>$uid,'created_at'=>now()]);return ['ok'=>true];}
    if($action==='conversation_create'){
      rateLimit('conversations',(string)$uid,20,3600);
      $kind=enumValue($d,'kind',['direct','group']);
      if($kind==='direct'){$cid=transaction(fn()=>directConversation($uid,intId($d['user_id']??0)));return ['id'=>$cid];}
      $name=str($d,'name',2,100);$ids=$d['members']??[];if(!is_array($ids)||count($ids)<1||count($ids)>49)throw new AppError('Топқа 1–49 қатысушы таңдаңыз.');$ids=array_values(array_unique(array_map('intId',$ids)));$ids=array_values(array_diff($ids,[$uid]));if(!$ids)throw new AppError('Кемінде бір басқа қатысушы қажет.');
      foreach($ids as $id)if(!one('SELECT id FROM users WHERE id=?',[$id]))throw new AppError('Қатысушы табылмады.');
      $cid=transaction(function()use($uid,$name,$ids){query('INSERT INTO conversations(kind,name,owner_id,created_at) VALUES(?,?,?,?)',['group',$name,$uid,now()]);$cid=(int)db()->lastInsertId();foreach([$uid,...$ids] as $id)query('INSERT INTO conversation_members(conversation_id,user_id,joined_at) VALUES(?,?,?)',[$cid,$id,now()]);return $cid;});return ['id'=>$cid];
    }
    if($action==='group_member'){
      $cid=intId($d['conversation_id']??0);$c=membership($cid,$uid);if($c['kind']!=='group'||(int)$c['owner_id']!==$uid)throw new AppError('Тек топ иесі қатысушыларды басқарады.',403);$target=intId($d['user_id']??0);if($target===$uid)throw new AppError('Топ иесін алып тастауға болмайды.');
      if(($d['operation']??'')==='remove')query('DELETE FROM conversation_members WHERE conversation_id=? AND user_id=?',[$cid,$target]);else{if(!one('SELECT id FROM users WHERE id=?',[$target]))throw new AppError('Қатысушы табылмады.');if((int)one('SELECT COUNT(*) AS n FROM conversation_members WHERE conversation_id=?',[$cid])['n']>=50)throw new AppError('Топ лимиті — 50 адам.');insertIgnore('conversation_members',['conversation_id'=>$cid,'user_id'=>$target,'last_read_id'=>0,'joined_at'=>now()]);}return ['ok'=>true];
    }
    if($action==='message_send'){
      rateLimit('messages',(string)$uid,60,60);$cid=intId($d['conversation_id']??0);membership($cid,$uid);$body=str($d,'body',1,4000);$key=str($d,'client_key',16,64);
      $prior=one('SELECT conversation_id,body FROM messages WHERE user_id=? AND client_key=?',[$uid,$key]);
      if($prior&&((int)$prior['conversation_id']!==$cid||$prior['body']!==$body))throw new AppError('Бұл хабарлама сұрауы бұрын басқа мазмұнмен сақталған. Мәтінді өзгертіп қайталаңыз.',409);
      // Membership and insertion share a transaction; removed members cannot send new messages.
      transaction(function()use($cid,$uid,$key,$body){$lock=db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';if(!one('SELECT user_id FROM conversation_members WHERE conversation_id=? AND user_id=?'.$lock,[$cid,$uid]))throw new AppError('Чатқа рұқсат жоқ.',403);insertIgnore('messages',['conversation_id'=>$cid,'user_id'=>$uid,'client_key'=>$key,'body'=>$body,'created_at'=>now()]);});
      return ['ok'=>true];
    }
    if($action==='message_read'){$cid=intId($d['conversation_id']??0);membership($cid,$uid);$max=intId($d['message_id']??0);if(!one('SELECT id FROM messages WHERE id=? AND conversation_id=?',[$max,$cid]))throw new AppError('Хабарлама табылмады.');query('UPDATE conversation_members SET last_read_id=? WHERE conversation_id=? AND user_id=? AND last_read_id<?',[$max,$cid,$uid,$max]);return ['ok'=>true];}
    if($action==='interest'){$id=intId($d['project_id']??0);$p=project($id);if((int)$p['user_id']===$uid)throw new AppError('Бұл өз жобаңыз.');$kind=enumValue($d,'kind',['join','partner','sale']);if($kind==='sale'&&$p['market_kind']!=='sale')throw new AppError('Бұл жоба сатуға қойылмаған.');rateLimit('interests',(string)$uid,15,3600);$cid=transaction(function()use($id,$uid,$p,$kind){$cid=directConversation($uid,(int)$p['user_id']);$old=one('SELECT id FROM interests WHERE project_id=? AND user_id=? AND kind=?',[$id,$uid,$kind]);if(!$old){query('INSERT INTO interests(project_id,user_id,kind,conversation_id,created_at) VALUES(?,?,?,?,?)',[$id,$uid,$kind,$cid,now()]);$labels=['join'=>'командаға қосылу','partner'=>'серіктестік','sale'=>'идеяны сатып алу шарттары'];query('INSERT INTO messages(conversation_id,user_id,client_key,body,created_at) VALUES(?,?,?,?,?)',[$cid,$uid,bin2hex(random_bytes(16)),'«'.$p['title'].'» жобасы бойынша '.$labels[$kind].' туралы сөйлескім келеді.',now()]);}return $cid;});return ['conversation_id'=>$cid];}
    if($action==='upload_image'){
      rateLimit('uploads',(string)$uid,10,3600);$file=$_FILES['image']??null;if(!$file||$file['error']!==UPLOAD_ERR_OK||$file['size']>2*1024*1024)throw new AppError('2 МБ дейінгі сурет таңдаңыз.');
      $mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);$extensions=['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp'];$size=@getimagesize($file['tmp_name']);if(!isset($extensions[$mime])||!$size||$size[0]>6000||$size[1]>6000)throw new AppError('PNG/JPEG/WebP суреті қажет, өлшемі 6000px дейін.');$name=bin2hex(random_bytes(16)).'.'.$extensions[$mime];if(!move_uploaded_file($file['tmp_name'],__DIR__.'/uploads/'.$name))throw new AppError('Сурет сақталмады.',500);return ['url'=>'uploads/'.$name];
    }
    throw new AppError('Әрекет табылмады.',404);
}
function baseReads(string $action): array {
    if($action==='discussion')return discussion(intId($_GET['project_id']??0),$_GET);
    if($action==='projects')return projectList($_GET);
    if($action==='project'){$p=project(intId($_GET['id']??0),true);$p=array_merge($p,socialSummary((int)$p['id'],(int)(user()['id']??0)));$p['reviews']=all('SELECT r.*,u.name AS reviewer FROM reviews r JOIN users u ON u.id=r.user_id WHERE r.project_id=? ORDER BY r.id DESC LIMIT 100',[$p['id']]);$p['review_count']=(int)one('SELECT COUNT(*) AS n FROM reviews WHERE project_id=?',[$p['id']])['n'];$p['score']=one('SELECT AVG((innovation+impact+feasibility+presentation)/4.0) AS score FROM reviews WHERE project_id=?',[$p['id']])['score'];return projectSummary($p);}
    if($action==='challenge'){$week=challengeWeek();$previous=challengeWeek((new DateTimeImmutable('now',new DateTimeZone(config()['timezone']??'Asia/Oral')))->modify('-7 days'));$past=challengeBoard($previous);$winner=null;foreach($past as $p)if((int)$p['review_count']>0){$winner=$p;break;}return ['current'=>$week,'entries'=>challengeBoard($week),'previous'=>$previous,'winner'=>$winner];}
    $u=requireUser();$uid=(int)$u['id'];
    if($action==='friends')return friendsList($uid);
    if($action==='favorites'){return ['items'=>array_map('projectSummary',all('SELECT p.*,u.name AS author,'.socialFields().'(SELECT COUNT(*) FROM reviews r WHERE r.project_id=p.id) AS review_count,(SELECT AVG((r.innovation+r.impact+r.feasibility+r.presentation)/4.0) FROM reviews r WHERE r.project_id=p.id) AS score FROM favorites f JOIN projects p ON p.id=f.project_id JOIN users u ON u.id=p.user_id WHERE f.user_id=? AND p.deleted=0 AND p.hidden=0 ORDER BY p.id DESC',[$uid]))];}
    if($action==='users'){$q='%'.mb_substr((string)($_GET['q']??''),0,80).'%';return ['items'=>all('SELECT id,name,bio,skills FROM users WHERE id<>? AND (name LIKE ? OR skills LIKE ?) ORDER BY id DESC LIMIT 50',[$uid,$q,$q])];}
    if($action==='conversations'){
      $rows=all('SELECT c.*,m.last_read_id,(SELECT body FROM messages x WHERE x.conversation_id=c.id ORDER BY x.id DESC LIMIT 1) AS last_message,(SELECT MAX(id) FROM messages x WHERE x.conversation_id=c.id) AS last_message_id,(SELECT COUNT(*) FROM messages x WHERE x.conversation_id=c.id AND x.id>m.last_read_id AND x.user_id<>?) AS unread FROM conversations c JOIN conversation_members m ON m.conversation_id=c.id WHERE m.user_id=? ORDER BY last_message_id DESC,c.id DESC',[$uid,$uid]);
      foreach($rows as &$c){unset($c['direct_key']);$c['members']=all('SELECT u.id,u.name,u.skills FROM users u JOIN conversation_members m ON m.user_id=u.id WHERE m.conversation_id=?',[$c['id']]);if($c['kind']==='direct')foreach($c['members'] as $person)if((int)$person['id']!==$uid)$c['name']=$person['name'];}return ['items'=>$rows];
    }
    if($action==='messages'){
      $cid=intId($_GET['conversation_id']??0);membership($cid,$uid);$after=max(0,(int)($_GET['after']??0));$before=max(0,(int)($_GET['before']??0));$params=[$cid];$extra='';if($before){$extra=' AND x.id<?';$params[]=$before;}elseif($after){$extra=' AND x.id>?';$params[]=$after;}
      $rows=all('SELECT x.id,x.conversation_id,x.user_id,x.body,x.created_at,u.name AS sender,(SELECT a.id FROM audio_assets a WHERE a.message_id=x.id) AS audio_id FROM messages x JOIN users u ON u.id=x.user_id WHERE x.conversation_id=?'.$extra.' ORDER BY x.id '.($after&&!$before?'ASC':'DESC').' LIMIT 60',$params);if(!$after||$before)$rows=array_reverse($rows);
      $first=$rows?(int)$rows[0]['id']:0;$hasOlder=$first>0&&one('SELECT id FROM messages WHERE conversation_id=? AND id<? LIMIT 1',[$cid,$first])!==null;
      return ['items'=>$rows,'has_older'=>$hasOlder];
    }
    throw new AppError('Бет табылмады.',404);
}
if (defined('ORLEU_TEST') && ORLEU_TEST === true) return;
try {
    startSession();config();installed();
    $action=(string)($_GET['action']??'bootstrap');$method=$_SERVER['REQUEST_METHOD']??'GET';
    if($method==='POST'){csrf();$raw=file_get_contents('php://input');if(strlen($raw)>20000)throw new AppError('Сұрау тым үлкен.',413);$d=str_contains($_SERVER['CONTENT_TYPE']??'','multipart/form-data')?[]:json_decode($raw,true);if(!is_array($d))throw new AppError('JSON сұрауы жарамсыз.');response(dispatch($action,$d));}
    if($method!=='GET')throw new AppError('HTTP әдісі рұқсат етілмеген.',405);
    if($action==='bootstrap')response(bootstrap());response(reads($action));
} catch(AppError $e){response(['error'=>$e->getMessage()],$e->status);}
catch(Throwable $e){error_log('Orleu: '.get_class($e).': '.$e->getMessage());response(['error'=>'Сервер сұрауды аяқтай алмады. Дерекқор баптауын және сервер журналын тексеріңіз.'],500);}
