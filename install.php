<?php
declare(strict_types=1);
require __DIR__.'/lib/core.php';
require __DIR__.'/lib/schema.php';
startSession();$error='';$complete=false;
try{$c=config();try{$complete=one("SELECT value FROM app_meta WHERE name='installed'")!==null;}catch(PDOException $e){$complete=false;}
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'&&!$complete){
    if(!hash_equals($_SESSION['csrf'],(string)($_POST['csrf']??'')))throw new AppError('Бетті жаңартыңыз.');
    rateLimitIfAvailable();
    $key=(string)($c['setup_key']??'');if(strlen($key)<32||str_starts_with($key,'CHANGE_ME'))throw new AppError('config.php ішіндегі setup_key мәнін жеке кездейсоқ кілтке ауыстырыңыз (32+ таңба).');
    if(!hash_equals($key,(string)($_POST['setup_key']??'')))throw new AppError('Орнату кілті қате.');
    $name=str($_POST,'name',2,80);$email=mb_strtolower(str($_POST,'email',5,190));$password=str($_POST,'password',10,72);
    if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($password)>72)throw new AppError('Email не құпиясөз жарамсыз.');
    installSchema(db());
    transaction(function()use($name,$email,$password){if(one("SELECT value FROM app_meta WHERE name='installed'"))throw new AppError('Сайт орнатылған.');query('INSERT INTO app_meta(name,value) VALUES(?,?)',['installed',now()]);query('INSERT INTO users(name,email,password_hash,role,created_at) VALUES(?,?,?,?,?)',[$name,$email,password_hash($password,PASSWORD_DEFAULT),'admin',now()]);});
    $complete=true;
}}catch(Throwable $e){$error=$e instanceof AppError?$e->getMessage():'Дерекқорға қосылу мүмкін болмады. config.php параметрлерін тексеріңіз.';error_log('Orleu setup: '.$e->getMessage());}
function rateLimitIfAvailable(): void {try{rateLimit('install',$_SERVER['REMOTE_ADDR']??'local',10,900);}catch(PDOException $e){/* Before schema installation only the private setup key protects the installer. */}}
function h(string $s): string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?><!doctype html><html lang="kk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Örleu · Орнату</title><link rel="stylesheet" href="assets/app.css"></head><body class="setup-body"><main class="setup-card"><a class="brand" href="index.html">örleu<span>✳</span></a><p class="eyebrow">FOUNDER OS / SETUP</p><h1><?= $complete?'Бәрі дайын.':'Ортақ кеңістікті іске қос.' ?></h1><?php if($complete): ?><p>Дерекқор мен әкімші аккаунты жасалды. Жүйеге кіріп, алғашқы жобаны қосыңыз.</p><a class="button ink" href="index.html">Сайтты ашу</a><p class="fine">Орнатқыш қайта орнатуға жабылды. Қосымша сақтық үшін install.php файлын хостингтен алып тастаңыз.</p><?php else: ?><p>Алдымен config.example.php файлын config.php деп көшіріп, MySQL параметрлерін және жеке setup_key кілтін толтырыңыз.</p><?php if($error): ?><p class="error"><?=h($error)?></p><?php endif ?><form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['csrf'])?>"><label>Орнату кілті<input name="setup_key" type="password" required autocomplete="off"></label><label>Әкімші аты<input name="name" required minlength="2" maxlength="80" autocomplete="name"></label><label>Email<input name="email" type="email" required autocomplete="email"></label><label>Құпиясөз<input name="password" type="password" required minlength="10" maxlength="72" autocomplete="new-password"></label><button class="button ink">Орнату</button></form><?php endif ?></main></body></html>
