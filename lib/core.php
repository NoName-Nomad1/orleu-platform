<?php
declare(strict_types=1);
class AppError extends RuntimeException {
    public int $status;
    public function __construct(string $message, int $status=400) { parent::__construct($message); $this->status=$status; }
}
function config(): array {
    static $config;
    if ($config!==null) return $config;
    $file = getenv('ORLEU_CONFIG') ?: dirname(__DIR__).'/config.php';
    if (!is_file($file)) throw new AppError('Орнату қажет: config.example.php файлын config.php деп көшіріп, дерекқор параметрлерін толтырыңыз.',503);
    $config=require $file;
    if (!is_array($config)) throw new AppError('Сервер баптауы жарамсыз.',503);
    return $config;
}
function db(): PDO {
    static $db;
    if ($db) return $db;
    $c=config();
    $db=new PDO($c['db_dsn'],$c['db_user']??'', $c['db_password']??'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite') { $db->exec('PRAGMA foreign_keys=ON'); $db->exec('PRAGMA busy_timeout=5000'); }
    return $db;
}
function query(string $sql,array $values=[]): PDOStatement { $s=db()->prepare($sql);$s->execute($values);return $s; }
function one(string $sql,array $values=[]): ?array { return query($sql,$values)->fetch()?:null; }
function all(string $sql,array $values=[]): array { return query($sql,$values)->fetchAll(); }
function now(): string { return gmdate('Y-m-d H:i:s'); }
function insertIgnore(string $table,array $values): int {
    $prefix=db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?'INSERT IGNORE':'INSERT OR IGNORE';
    $columns=array_keys($values);
    return query($prefix.' INTO '.$table.' ('.implode(',',$columns).') VALUES ('.implode(',',array_fill(0,count($columns),'?')).')',array_values($values))->rowCount();
}
function transaction(callable $fn) {
    db()->beginTransaction();
    try { $result=$fn();db()->commit();return $result; }
    catch(Throwable $e){if(db()->inTransaction())db()->rollBack();throw $e;}
}
function startSession(): void {
    if(session_status()===PHP_SESSION_ACTIVE)return;
    ini_set('session.use_strict_mode','1');
    session_name('orleu_session');
    session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off','httponly'=>true,'samesite'=>'Lax']);
    if(!session_start())throw new AppError('Сервер сессияны аша алмады. Хостингтің session.save_path баптауын тексеріңіз.',503);
    if(empty($_SESSION['csrf']))$_SESSION['csrf']=bin2hex(random_bytes(32));
}
function csrf(): void {
    $given=$_SERVER['HTTP_X_CSRF_TOKEN']??'';
    if(!is_string($given)||!hash_equals($_SESSION['csrf']??'', $given))throw new AppError('Бетті жаңартып, әрекетті қайталаңыз.',403);
}
function user(): ?array {
    return empty($_SESSION['uid'])?null:one('SELECT id,name,email,bio,skills,role,created_at FROM users WHERE id=?',[(int)$_SESSION['uid']]);
}
function requireUser(): array { $u=user();if(!$u)throw new AppError('Аккаунтқа кіріңіз.',401);return $u; }
function installed(): void {try{$row=one("SELECT value FROM app_meta WHERE name='installed'");}catch(PDOException $e){throw new AppError('Дерекқорды орнату қажет. install.php бетін ашыңыз.',503);}if(!$row)throw new AppError('Алдымен install.php арқылы орнатыңыз.',503);$version=one("SELECT value FROM app_meta WHERE name='schema_version'");if(!$version||(int)$version['value']<3)throw new AppError('Әлеуметтік мүмкіндіктер үшін upgrade.php арқылы дерекқорды жаңартыңыз.',503);}
function str(array $data,string $key,int $min,int $max): string {
    $s=$data[$key]??'';if(!is_string($s))throw new AppError('Өріс пішімі қате: '.$key);
    $s=trim($s);$len=mb_strlen($s);
    if($len<$min||$len>$max)throw new AppError($key.' өрісі '.$min.'–'.$max.' таңба болуы керек.');return $s;
}
function intId($value): int {if(filter_var($value,FILTER_VALIDATE_INT)===false||(int)$value<1)throw new AppError('ID жарамсыз.');return (int)$value;}
function enumValue(array $data,string $key,array $options): string {$v=str($data,$key,0,100);if(!in_array($v,$options,true))throw new AppError('Таңдау жарамсыз: '.$key);return $v;}
function webURL($value,bool $image=false): string {
    if(!is_string($value))throw new AppError('Сілтеме пішімі қате.');$v=trim($value);if($v==='')return '';
    if($image&&preg_match('~^uploads/[a-f0-9]{32}\.(png|jpg|webp)$~D',$v))return $v;
    if(strlen($v)>1500||!filter_var($v,FILTER_VALIDATE_URL)||!in_array(strtolower(parse_url($v,PHP_URL_SCHEME)??''),['https','http'],true))throw new AppError('Тек http/https сілтемелері рұқсат.');return $v;
}
function rateLimit(string $name,string $identity,int $limit,int $seconds): void {
    $window=(int)floor(time()/$seconds);$key=$name.':'.hash('sha256',$identity).':'.$window;
    insertIgnore('rate_limits',['bucket'=>$key,'count'=>0,'expires_at'=>($window+1)*$seconds]);
    $s=query('UPDATE rate_limits SET count=count+1 WHERE bucket=? AND count<?',[$key,$limit]);
    if($s->rowCount()!==1)throw new AppError('Өте көп сұрау. Кейінірек қайталаңыз.',429);
    if(random_int(1,100)===1)query('DELETE FROM rate_limits WHERE expires_at<?',[time()-3600]);
}
function award(int $uid,string $event,int $points): int {return insertIgnore('xp_events',['user_id'=>$uid,'event_key'=>$event,'points'=>$points,'created_at'=>now()])?$points:0;}
function xpProfile(int $uid): array {
    $xp=(int)(one('SELECT COALESCE(SUM(points),0) AS xp FROM xp_events WHERE user_id=?',[$uid])['xp']??0);
    $level=(int)floor($xp/100)+1;
    $title=$level>=20?'Visionary':($level>=10?'Innovator':($level>=5?'Builder':'Founder'));
    $count=(int)one('SELECT COUNT(*) AS n FROM projects WHERE user_id=? AND deleted=0',[$uid])['n'];
    $reviews=(int)one('SELECT COUNT(*) AS n FROM reviews r JOIN projects p ON p.id=r.project_id WHERE p.user_id=? AND p.deleted=0',[$uid])['n'];
    $reviews+=(int)one('SELECT COUNT(*) AS n FROM project_comments c JOIN projects p ON p.id=c.project_id WHERE p.user_id=? AND c.user_id<>? AND p.deleted=0 AND c.deleted=0',[$uid,$uid])['n'];
    $top=all('SELECT p.id,p.user_id,AVG((r.innovation+r.impact+r.feasibility+r.presentation)/4.0) AS score FROM projects p JOIN reviews r ON r.project_id=p.id WHERE p.deleted=0 AND p.hidden=0 GROUP BY p.id,p.user_id ORDER BY score DESC,COUNT(r.id) DESC,p.id ASC LIMIT 3');
    $top3=count(array_filter($top,fn($p)=>(int)$p['user_id']===$uid))>0;
    $innovator=one('SELECT p.id FROM projects p JOIN reviews r ON r.project_id=p.id WHERE p.user_id=? AND p.deleted=0 GROUP BY p.id HAVING AVG(r.innovation)>=8 AND COUNT(r.id)>=3 LIMIT 1',[$uid])!==null;
    return ['xp'=>$xp,'level'=>$level,'title'=>$title,'progress'=>$xp%100,'next_level_xp'=>$level*100,'badges'=>[
      ['icon'=>'🌱','title'=>'Алғашқы идея','description'=>'1 жоба жариялау','earned'=>$count>=1],
      ['icon'=>'🚀','title'=>'Сериялық фаундер','description'=>'5 жоба жариялау','earned'=>$count>=5],
      ['icon'=>'⭐','title'=>'Қауым назары','description'=>'Жобаларыңа 50 пікір жинау','earned'=>$reviews>=50],
      ['icon'=>'🏆','title'=>'ТОП 3','description'=>'Қазіргі рейтингтегі үздік үштік','earned'=>$top3],
      ['icon'=>'💡','title'=>'Инноватор','description'=>'Кемінде 3 пікір; жаңашылдықтың орташа балы ≥8','earned'=>$innovator],
    ]];
}
function project(int $id,bool $ownerAccess=false): array {
    $p=one('SELECT p.*,u.name AS author,u.skills FROM projects p JOIN users u ON u.id=p.user_id WHERE p.id=? AND p.deleted=0',[$id]);
    if(!$p||((int)$p['hidden']===1&&(!$ownerAccess||!user()||((int)user()['id']!==(int)$p['user_id']&&user()['role']!=='admin'))))throw new AppError('Жоба табылмады.',404);
    return $p;
}
function ownProject(int $id,array $u): array {$p=project($id,true);if((int)$p['user_id']!==(int)$u['id']&&$u['role']!=='admin')throw new AppError('Жобаны өзгертуге рұқсат жоқ.',403);return $p;}
function membership(int $cid,int $uid): array {
    $c=one('SELECT c.*,m.last_read_id FROM conversations c JOIN conversation_members m ON m.conversation_id=c.id WHERE c.id=? AND m.user_id=?',[$cid,$uid]);
    if(!$c)throw new AppError('Бұл чатқа кіруге рұқсат жоқ.',403);return $c;
}
function directConversation(int $a,int $b): int {
    if($a===$b||!one('SELECT id FROM users WHERE id=?',[$b]))throw new AppError('Қатысушы табылмады.');
    $key=min($a,$b).':'.max($a,$b);
    insertIgnore('conversations',['kind'=>'direct','name'=>'','owner_id'=>$a,'direct_key'=>$key,'created_at'=>now()]);
    $cid=(int)one('SELECT id FROM conversations WHERE direct_key=?',[$key])['id'];
    foreach([$a,$b] as $id)insertIgnore('conversation_members',['conversation_id'=>$cid,'user_id'=>$id,'last_read_id'=>0,'joined_at'=>now()]);
    return $cid;
}
function challengeWeek(?DateTimeImmutable $date=null): array {
    $date=$date??new DateTimeImmutable('now',new DateTimeZone(config()['timezone']??'Asia/Oral'));
    $monday=$date->modify('monday this week')->setTime(0,0);
    $end=$monday->modify('+7 days');
    $themes=[['Жасыл технология','Экология','Қалдық, энергия немесе ресурсты үнемдейтін шешім ұсын.'],['Білім баршаға','Білім беру','Оқуды қолжетімді әрі түсінікті ететін идея жаса.'],['AI for good','IT және AI','Күнделікті мәселені жасанды интеллект арқылы шеш.'],['Қоғамға көмектес','Әлеуметтік жоба','Адамдарды жақындастыратын пайдалы сервис ұсын.']];
    $index=((int)$monday->format('W')-1)%count($themes);[$title,$category,$brief]=$themes[$index];
    return ['week_start'=>$monday->format('Y-m-d'),'ends_at'=>$end->format(DateTimeInterface::ATOM),'start_utc'=>$monday->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),'end_utc'=>$end->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),'title'=>$title,'category'=>$category,'brief'=>$brief];
}
function challengeBoard(array $week): array {
    return all('SELECT p.id,p.title,p.user_id,u.name AS author,COUNT(r.id) AS review_count,AVG((r.innovation+r.impact+r.feasibility+r.presentation)/4.0) AS score FROM challenge_entries e JOIN projects p ON p.id=e.project_id JOIN users u ON u.id=p.user_id LEFT JOIN reviews r ON r.project_id=p.id AND r.created_at>=? AND r.created_at<? WHERE e.week_start=? AND p.deleted=0 AND p.hidden=0 GROUP BY p.id,p.title,p.user_id,u.name ORDER BY score DESC,review_count DESC,p.id ASC',[$week['start_utc'],$week['end_utc'],$week['week_start']]);
}
