<?php
declare(strict_types=1);
function voiceDispatch(string $action,array $d,array $u): array {
    $uid=(int)$u['id'];
    if($action==='audio_upload'){
      rateLimit('audio_upload',(string)$uid,20,3600);$f=$_FILES['audio']??null;
      if(!$f||$f['error']!==UPLOAD_ERR_OK||$f['size']>8*1024*1024||$f['size']<20)throw new AppError('8 МБ дейінгі аудио таңдаңыз.');
      $mime=(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);$types=['audio/webm'=>'webm','video/webm'=>'webm','audio/ogg'=>'ogg','application/ogg'=>'ogg','audio/mp4'=>'m4a','video/mp4'=>'m4a','audio/x-m4a'=>'m4a','audio/wav'=>'wav','audio/x-wav'=>'wav','audio/mpeg'=>'mp3'];if(!isset($types[$mime]))throw new AppError('WebM, OGG, M4A, WAV не MP3 аудиосы қажет.');
      $dir=__DIR__.'/storage/audio';if(!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir))throw new AppError('Аудио қалтасы ашылмады.',500);$name=bin2hex(random_bytes(16)).'.'.$types[$mime];if(!move_uploaded_file($f['tmp_name'],$dir.'/'.$name))throw new AppError('Аудио сақталмады.',500);
      query('INSERT INTO audio_assets(user_id,filename,mime,bytes,created_at) VALUES(?,?,?,?,?)',[$uid,$name,$mime,$f['size'],now()]);return ['id'=>(int)db()->lastInsertId()];
    }
    $audio=intId($d['audio_id']??0);$key=str($d,'client_key',16,64);$context=enumValue($d,'context',['message','comment']);$target=intId($d['target_id']??0);$asset=one('SELECT * FROM audio_assets WHERE id=? AND user_id=?',[$audio,$uid]);if(!$asset)throw new AppError('Өз аудиофайлыңызды таңдаңыз.',403);
    if($context==='message'){
      membership($target,$uid);rateLimit('messages',(string)$uid,60,60);
      $mid=transaction(function()use($audio,$uid,$target,$key){$lock=db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';if(!one('SELECT user_id FROM conversation_members WHERE conversation_id=? AND user_id=?'.$lock,[$target,$uid]))throw new AppError('Чатқа рұқсат жоқ.',403);$a=one('SELECT * FROM audio_assets WHERE id=? AND user_id=?'.$lock,[$audio,$uid]);$existing=one('SELECT id,conversation_id FROM messages WHERE user_id=? AND client_key=?',[$uid,$key]);if($existing){if((int)$existing['conversation_id']!==$target||(int)$a['message_id']!==(int)$existing['id'])throw new AppError('Аудио сұрауы қақтығысы.',409);return (int)$existing['id'];}if($a['message_id']||$a['comment_id'])throw new AppError('Бұл аудио бұрын жіберілген.',409);query('INSERT INTO messages(conversation_id,user_id,client_key,body,created_at) VALUES(?,?,?,?,?)',[$target,$uid,$key,'🎤 Аудио хабарлама',now()]);$mid=(int)db()->lastInsertId();query('UPDATE audio_assets SET message_id=? WHERE id=?',[$mid,$audio]);return $mid;});
      smartAfter('message_send',['client_key'=>$key],[], $u);return ['id'=>$mid,'ok'=>true];
    }
    $p=project($target,true);rateLimit('discussion',(string)$uid,30,900);
    $r=transaction(function()use($audio,$uid,$target,$key,$p){$lock=db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';$a=one('SELECT * FROM audio_assets WHERE id=? AND user_id=?'.$lock,[$audio,$uid]);$existing=one('SELECT id,project_id FROM project_comments WHERE user_id=? AND client_key=?',[$uid,$key]);if($existing){if((int)$existing['project_id']!==$target||(int)$a['comment_id']!==(int)$existing['id'])throw new AppError('Аудио сұрауы қақтығысы.',409);return ['id'=>(int)$existing['id'],'xp_awarded'=>0];}if($a['message_id']||$a['comment_id'])throw new AppError('Бұл аудио бұрын жіберілген.',409);query('INSERT INTO project_comments(project_id,user_id,client_key,body,created_at) VALUES(?,?,?,?,?)',[$target,$uid,$key,'🎤 Дауыстық пікір',now()]);$id=(int)db()->lastInsertId();query('UPDATE audio_assets SET comment_id=? WHERE id=?',[$id,$audio]);return ['id'=>$id,'xp_awarded'=>(int)$p['user_id']===$uid?0:award($uid,'comment:'.$target,20)];});
    smartAfter('comment_save',['project_id'=>$target],$r,$u);return $r+socialSummary($target,$uid);
}
function authorizedAudio(int $id): array {
    $a=one('SELECT * FROM audio_assets WHERE id=?',[$id]);if(!$a)throw new AppError('Аудио табылмады.',404);
    if($a['message_id']){$u=requireUser();$m=one('SELECT conversation_id FROM messages WHERE id=?',[$a['message_id']]);if(!$m)throw new AppError('Аудио табылмады.',404);membership((int)$m['conversation_id'],(int)$u['id']);}
    elseif($a['comment_id']){$c=one('SELECT project_id,deleted FROM project_comments WHERE id=?',[$a['comment_id']]);if(!$c||$c['deleted'])throw new AppError('Аудио жойылған.',404);project((int)$c['project_id'],true);}
    elseif((int)(user()['id']??0)!==(int)$a['user_id'])throw new AppError('Аудиоға рұқсат жоқ.',403);
    if(!preg_match('/^[a-f0-9]{32}\.(webm|ogg|m4a|wav|mp3)$/D',$a['filename']))throw new AppError('Аудио жарамсыз.',404);return $a;
}
