<?php
declare(strict_types=1);
require __DIR__.'/lib/core.php';require __DIR__.'/lib/schema.php';
$error='';$done=false;
try{startSession();$c=config();if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
 if(!hash_equals($_SESSION['csrf'],(string)($_POST['csrf']??'')))throw new AppError('Бетті жаңартыңыз.');
 rateLimit('upgrade',$_SERVER['REMOTE_ADDR']??'local',10,900);
 $key=(string)($c['setup_key']??'');if(strlen($key)<32||str_starts_with($key,'CHANGE_ME')||!hash_equals($key,(string)($_POST['setup_key']??'')))throw new AppError('Жеке setup_key кілті қате.');
 $admin=one("SELECT * FROM users WHERE email=? AND role='admin'",[mb_strtolower(str($_POST,'email',5,190))]);if(!$admin||!password_verify(str($_POST,'password',1,72),$admin['password_hash']))throw new AppError('Әкімші email немесе құпиясөз қате.');
 installSchema(db());$done=true;
}}catch(Throwable $e){$error=$e instanceof AppError?$e->getMessage():'Жаңарту орындалмады. config.php және сервер журналын тексеріңіз.';error_log('Orleu upgrade: '.$e->getMessage());}
function e(string $s):string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?><!doctype html><html lang="kk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Örleu · Жаңарту</title><link rel="stylesheet" href="assets/app.css"></head><body class="setup-body"><main class="setup-card"><a class="brand" href="index.html">örleu<span>✳</span></a><span class="eyebrow">SMART UPDATE / DATABASE V3</span><h1><?=$done?'Жаңарту дайын.':'Қауымды жақындат.'?></h1><?php if($done):?><p>Dashboard, хабарламалар, прогресс, күнтізбе және аудио кестелері қосылды. Бұрынғы деректер сақталды.</p><a class="button ink" href="index.html">Сайтқа оралу</a><?php else:?><p>Алдымен MySQL резервтік көшірмесін сақтаңыз. Жаңарту жаңа кестелерді қосады, бұрынғы жобалар мен чаттарды өшірмейді. Бұл қадам тек ескі орнатылған нұсқа үшін. Жаңа сайтты install.php арқылы орнатыңыз.</p><?php if($error):?><p class="error"><?=e($error)?></p><?php endif?><form method="post"><input type="hidden" name="csrf" value="<?=e($_SESSION['csrf']??'')?>"><label>config.php ішіндегі setup_key<input name="setup_key" type="password" required autocomplete="off"></label><label>Әкімші email<input name="email" type="email" required autocomplete="email"></label><label>Әкімші құпиясөзі<input name="password" type="password" required maxlength="72" autocomplete="current-password"></label><button class="button ink" type="submit">Қосымша кестелерді орнату</button></form><?php endif?></main></body></html>
