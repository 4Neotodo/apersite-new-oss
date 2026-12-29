<?php
/** Pure WP stubs and temporary synthetic bytes. Never boot WordPress or its DB. */
declare(strict_types=1);

namespace Apersite\Core\Content {
    // Instrument byte reads without replacing the real SHA implementation.
    function hash_file(string $algorithm,string $path): string|false { $GLOBALS['musicHashCalls']=($GLOBALS['musicHashCalls']??0)+1;return \hash_file($algorithm,$path); }
    function sys_get_temp_dir(): string { return $GLOBALS['musicTestTempRoot']??\sys_get_temp_dir(); }
    function stat(string $path): array|false { return $GLOBALS['musicStatOverride'][$path]??\stat($path); }
    function file_get_contents(string $path,bool $include=false,mixed $context=null,int $offset=0,?int $length=null): string|false {
        if(!empty($GLOBALS['musicCacheReadThrow'])&&str_contains($path,'apersite-music-validation-'))throw new \RuntimeException('Injected temporary cache read failure');
        return \file_get_contents($path,$include,$context,$offset,$length);
    }
    function random_bytes(int $length): string { if(!empty($GLOBALS['musicCacheWriteThrow']))throw new \RuntimeException('Injected temporary cache write setup failure');return \random_bytes($length); }
}
namespace {

final class WP_Error
{
    public function __construct(private string $code, private string $message, private mixed $data = null) {}
    public function get_error_code(): string { return $this->code; }
    public function get_error_message(): string { return $this->message; }
    public function get_error_data(): mixed { return $this->data; }
}
final class WP_Post
{
    public function __construct(public int $ID, public string $post_title = 'Synthetic audio', public string $post_mime_type = 'audio/wav', public string $post_type = 'attachment', public string $post_status = 'inherit') {}
}
function is_wp_error(mixed $v): bool { return $v instanceof WP_Error; }
function current_user_can(string $cap, int $id = 0): bool { return $GLOBALS['allow'] && ! in_array($id, $GLOBALS['denied'], true); }
function get_post(int $id): ?WP_Post { return $GLOBALS['posts'][$id] ?? null; }
function get_post_meta(int $id, string $key, bool $single = true): mixed {
    $values=metadata_exists('post',$id,$key)?array($GLOBALS['meta'][$id][$key]):array();
    $values=array_merge($values,$GLOBALS['extraMeta'][$id][$key]??array());return $single?($values[0]??''):$values;
}
function update_post_meta(int $id, string $key, mixed $value): int|bool {
    $GLOBALS['writes'][] = array('meta', $id, $key);
    if(isset($GLOBALS['onMetaWrite']))($GLOBALS['onMetaWrite'])($id,$key);
    if (($GLOBALS['failMeta'] ?? '') === $key) { $GLOBALS['failMeta']=''; return false; }
    $GLOBALS['meta'][$id][$key] = sanitize_meta($key,wp_unslash($value),'post','attachment'); return 1;
}
function metadata_exists(string $type, int $id, string $key): bool { return array_key_exists($key, $GLOBALS['meta'][$id] ?? array()); }
function delete_post_meta(int $id, string $key): bool { unset($GLOBALS['meta'][$id][$key]); return true; }
function get_option(string $key, mixed $default = false): mixed { return $GLOBALS['options'][$key] ?? $default; }
function update_option(string $key, mixed $value, bool $autoload = false): bool { $GLOBALS['writes'][] = array('option', $key); $GLOBALS['options'][$key] = $value; return true; }
function get_posts(array $args): array {
    $ids = array();
    foreach ($GLOBALS['posts'] as $id => $post) {
        if ($post->post_type !== ($args['post_type'] ?? 'post') || ! in_array($post->post_status, (array) ($args['post_status'] ?? array()), true)) continue;
        if (isset($args['meta_key']) && ! array_key_exists($args['meta_key'], $GLOBALS['meta'][$id] ?? array())) continue;
        if (isset($args['meta_value']) && get_post_meta($id, $args['meta_key']) !== $args['meta_value']) continue;
        $ids[] = $id;
    }
    sort($ids); return $ids;
}
function wp_upload_dir(mixed $time = null, bool $create = true): array { return array('basedir' => $GLOBALS['uploads'], 'baseurl' => 'http://test.local/uploads', 'error' => false); }
function get_attached_file(int $id, bool $unfiltered = false): string|false { return isset($GLOBALS['meta'][$id]['_wp_attached_file']) ? $GLOBALS['uploads'].'/'.$GLOBALS['meta'][$id]['_wp_attached_file'] : ($GLOBALS['files'][$id] ?? false); }
function update_attached_file(int $id, string $path): int|bool { return update_post_meta($id, '_wp_attached_file', substr($path, strlen($GLOBALS['uploads'])+1)); }
function wp_get_attachment_url(int $id): string|false {
    $native = $GLOBALS['urlOverride'] ?: 'http://test.local/uploads/' . substr(str_replace('\\', '/', get_attached_file($id)), strlen(str_replace('\\', '/', $GLOBALS['uploads'])) + 1);
    return \Apersite\Core\Media\MediaStorage::filterAttachmentUrl($native, $id);
}
function get_allowed_mime_types(): array { return $GLOBALS['allowedMimes']; }
function wp_check_filetype_and_ext(string $file, string $name, array $mimes): array { $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION)); return array('ext' => isset($mimes[$ext]) ? $ext : false, 'type' => $mimes[$ext] ?? false); }
function wp_max_upload_size(): int { return 1048576; }
function sanitize_text_field(string $value): string { return trim(strip_tags($value)); }
function wp_parse_url(string $value): array|false { return parse_url($value); }
function wp_slash(mixed $value): mixed { return is_array($value) ? array_map('wp_slash',$value) : (is_string($value) ? addslashes($value) : $value); }
function wp_unslash(mixed $value): mixed { return is_array($value) ? array_map('wp_unslash',$value) : (is_string($value) ? stripslashes($value) : $value); }
function register_post_meta(string $type, string $key, array $args): void { $GLOBALS['registered'][] = $key; }
function sanitize_meta(string $key,mixed $value,string $type,string $subtype=''): mixed { return $key==='_aper_source_filename'?str_replace(' ','-',$value):$value; }
function maybe_serialize(mixed $value): string { return is_array($value)||is_object($value)?serialize($value):(string)$value; }
function maybe_unserialize(mixed $value): mixed { return is_string($value)&&preg_match('/^(a|O|s|i|b|d):/',$value)?unserialize($value):$value; }
function wp_cache_delete(int $id,string $group): bool { $GLOBALS['cacheDeletes'][]=array($id,$group);return true; }
define('ARRAY_A','ARRAY_A');
final class MusicWpdbStub {
    public string $postmeta='wp_postmeta';
    private array $prepared=array();
    public function prepare(string $query,mixed ...$args): string { $token='query-'.count($this->prepared);$this->prepared[$token]=array($query,$args);return $token; }
    private function rows(int $id,string $key): array {
        $values=get_post_meta($id,$key,false);$result=array();
        foreach($values as $index=>$value){
            $GLOBALS['metaIds'][$id][$key][$index]??=(string)++$GLOBALS['nextMetaId'];
            $result[]=array('meta_id'=>$GLOBALS['metaIds'][$id][$key][$index],'meta_value'=>maybe_serialize($value));
        }return $result;
    }
    public function get_results(string $token,string $mode): array { [,[$id,$key]]=$this->prepared[$token];return $this->rows($id,$key); }
    public function query(string $token): int|false {
        [$query,$args]=$this->prepared[$token];$delete=str_starts_with($query,'DELETE');
        if($delete){[$metaId,$id,$key,$expected]=$args;$value=null;}else{[$value,$metaId,$id,$key,$expected]=$args;}
        $GLOBALS['casWrites'][]=array('kind'=>$delete?'delete':'update','id'=>$id,'key'=>$key,'expected'=>$expected,'meta_id'=>$metaId);
        if(!str_contains($query,'BINARY meta_value = BINARY %s'))throw new RuntimeException('Missing byte-exact CAS predicate.');
        if(isset($GLOBALS['onCas']))($GLOBALS['onCas'])($id,$key);
        if(!empty($GLOBALS['failCas'])){$GLOBALS['failCas']=false;return false;}
        $rows=$this->rows($id,$key);
        if(count($rows)!==1||(int)$rows[0]['meta_id']!==$metaId||$rows[0]['meta_value']!==$expected)return 0;
        if($delete){unset($GLOBALS['meta'][$id][$key],$GLOBALS['metaIds'][$id][$key]);}
        else{$GLOBALS['meta'][$id][$key]=$value;}
        return 1;
    }
}
$wpdb=new MusicWpdbStub();$nextMetaId=0;$metaIds=$extraMeta=$casWrites=$cacheDeletes=array();

$plugin = getenv('APERSITE_TEST_PLUGIN_DIR') ?: dirname(__DIR__) . '/app/wp-content/plugins/apersite-core';
foreach (array('Support/Validator', 'Media/MediaStorageDriver', 'Media/LocalFilesystemDriver', 'Media/R2Driver', 'Media/InvalidMediaStorageDriver', 'Media/MediaStorage', 'Content/MusicLibrary', 'Content/MusicPackage') as $class) require_once $plugin . '/src/' . $class . '.php';
use Apersite\Core\Content\MusicLibrary as Music;

$temporary = sys_get_temp_dir() . '/apersite-music-test-' . bin2hex(random_bytes(6));
mkdir($temporary); $uploads = $temporary . '/uploads'; mkdir($uploads);
$musicTestTempRoot=$temporary;
$posts=$meta=$files=$options=$writes=$registered=$denied=array(); $allow=true; $urlOverride='';
$allowedMimes=array('wav'=>'audio/wav','mp3'=>'audio/mpeg');
$checks=array();
$assert=static function (string $name, bool $pass) use (&$checks): void { $checks[]=array('name'=>$name,'pass'=>$pass);if(!$pass) throw new RuntimeException($name); };
$error=static fn (mixed $value, string $code): bool => $value instanceof WP_Error && $value->get_error_code()===$code;
$wav=static function (int $sample): string { $data=str_repeat(pack('v',$sample),800);return 'RIFF'.pack('V',36+strlen($data)).'WAVEfmt '.pack('VvvVVvv',16,1,1,8000,16000,2,16).'data'.pack('V',strlen($data)).$data; };
$attach=static function (int $id, string $name, string $bytes, string $mime='audio/wav') use (&$posts,&$files,$uploads): void { $posts[$id]=new WP_Post($id,'曲目 '.$id,$mime);$files[$id]=$uploads.'/'.$name;file_put_contents($files[$id],$bytes); };
$failure=null;
try {
    Music::register();
    $assert('independent meta only; no old asset or rights fields', $registered===array('_aper_music_asset_id','_aper_music_artist'));
    $attach(1,'one.wav',$wav(0));$attach(2,'two.wav',$wav(1));$attach(3,'copy.wav',$wav(0));
    $allow=false;$assert('registration denies capability with zero writes',$error(Music::registerAttachment(1),'music_forbidden')&&$writes===array());$allow=true;
    $id1=Music::registerAttachment(1);$id2=Music::registerAttachment(2);
    $assert('WAV real bytes register independent SHA',is_string($id1)&&$id1===hash_file('sha256',$files[1])&&$id2!==$id1);
    $assert('registration does not claim old image/video identity',get_post_meta(1,'_aper_asset_id')===''&&get_post_meta(1,'_aper_media_type')==='');
    $assert('canonical verified copy uses SHA key and preserves original',get_post_meta(1,'_aper_storage_key')==='music/'.$id1.'/original.wav' && file_exists($files[1]) && hash_file('sha256',get_attached_file(1))===hash_file('sha256',$files[1]));
    $assert('idempotent re-registration',Music::registerAttachment(1)===$id1);
    $assert('successful registration never uses recovery SQL',$casWrites===array());
    $assert('same bytes on second attachment rejected',$error(Music::registerAttachment(3),'music_duplicate'));
    $assert('ordered list deduplicates preserving first occurrence',Music::savePlaylist(array($id2,$id1,$id2))===true&&get_option(Music::OPTION)===array($id2,$id1));
    $public=Music::playlist();
    $assert('public output has exactly id/title/artist/src',count($public)===2&&array_keys($public[0])===array('id','title','artist','src'));
    $assert('local URL works through existing storage driver',$public[0]['src']==='http://test.local/uploads/music/'.$id2.'/original.wav');
    $beforeHashes=$musicHashCalls;Music::playlist();
    $assert('public cache hit performs no full-byte SHA reads',$musicHashCalls===$beforeHashes);
    $cacheFiles=glob($temporary.'/apersite-music-validation-*/*.json');
    $assert('validation cache is bounded JSON in private temporary directory',count($cacheFiles)===2&&filesize($cacheFiles[0])<=512&&(fileperms(dirname($cacheFiles[0]))&0077)===0);
    $oldTitle=$posts[2]->post_title;$posts[2]->post_title='Metadata changed';$beforeHashes=$musicHashCalls;$changedPublic=Music::playlist();
    $assert('editorial metadata changes invalidate only the matching track',$musicHashCalls===$beforeHashes+1&&$changedPublic[0]['title']==='Metadata changed');$posts[2]->post_title=$oldTitle;Music::playlist();
    $expire=static function(array $paths,int $offset):void{foreach($paths as $cacheFile){$entry=json_decode(file_get_contents($cacheFile),true);$entry['verified_at']=time()+$offset;file_put_contents($cacheFile,json_encode($entry));}};
    $expire($cacheFiles,-31);$beforeHashes=$musicHashCalls;Music::playlist();
    $assert('expired 30-second entries trigger full validation',$musicHashCalls===$beforeHashes+2);
    $expire($cacheFiles,60);$beforeHashes=$musicHashCalls;Music::playlist();
    $assert('future timestamps cannot extend the verification interval',$musicHashCalls===$beforeHashes+2);
    foreach($cacheFiles as $cacheFile)file_put_contents($cacheFile,'{invalid-json');$beforeHashes=$musicHashCalls;Music::playlist();
    $assert('malformed cache JSON falls back to full validation',$musicHashCalls===$beforeHashes+2);
    $musicCacheReadThrow=true;$beforeHashes=$musicHashCalls;$withoutCache=Music::playlist();unset($musicCacheReadThrow);
    $assert('cache read exceptions fall back to full verification',$musicHashCalls===$beforeHashes+2&&count($withoutCache)===2);
    $expire($cacheFiles,-31);$musicCacheWriteThrow=true;$beforeHashes=$musicHashCalls;$withoutCache=Music::playlist();unset($musicCacheWriteThrow);
    $assert('cache write exceptions preserve fully verified playback',$musicHashCalls===$beforeHashes+2&&count($withoutCache)===2);Music::playlist();
    foreach($cacheFiles as $cacheFile){$entry=json_decode(file_get_contents($cacheFile),true);$entry['path']=$temporary.'/outside.wav';file_put_contents($cacheFile,json_encode($entry));}$beforeHashes=$musicHashCalls;Music::playlist();
    $assert('cache accepts exact schema and cannot supply an arbitrary source path',$musicHashCalls===$beforeHashes+2);
    $cacheFile=$cacheFiles[0];$cacheBytes=file_get_contents($cacheFile);$outside=$temporary.'/unrelated-cache.json';file_put_contents($outside,$cacheBytes);unlink($cacheFile);symlink($outside,$cacheFile);$beforeHashes=$musicHashCalls;Music::playlist();
    $assert('symlink cache file never trusted or overwritten',$musicHashCalls===$beforeHashes+1&&is_link($cacheFile)&&file_get_contents($outside)===$cacheBytes);unlink($cacheFile);file_put_contents($cacheFile,$cacheBytes);
    unlink($cacheFile);mkdir($cacheFile);$beforeHashes=$musicHashCalls;$uncached=Music::playlist();
    $assert('cache path/write collision falls back to full validation',$musicHashCalls===$beforeHashes+1&&count($uncached)===2&&is_dir($cacheFile));rmdir($cacheFile);Music::playlist();
    $cacheDirectory=dirname($cacheFile);rename($cacheDirectory,$cacheDirectory.'-held');mkdir($temporary.'/cache-escape');symlink($temporary.'/cache-escape',$cacheDirectory);$beforeHashes=$musicHashCalls;Music::playlist();
    $assert('symlink cache directory is isolated and remains empty',$musicHashCalls===$beforeHashes+2&&glob($temporary.'/cache-escape/*')===array());unlink($cacheDirectory);rename($cacheDirectory.'-held',$cacheDirectory);
    $beforeHashes=$musicHashCalls;Music::inspectAttachment(1,true);Music::savePlaylist(array($id2,$id1));Music::snapshot();
    $assert('strict inspection save and snapshot bypass valid public cache',$musicHashCalls===$beforeHashes+5);
    $beforeHashes=$musicHashCalls;$export=(new \Apersite\Core\Content\MusicPackage())->export($temporary.'/strict-export');
    $assert('actual package export still reads and verifies complete source bytes',$export['tracks']===2&&$musicHashCalls>=$beforeHashes+2);
    $path1=get_attached_file(1);clearstatcache(true,$path1);$musicStatOverride[$path1]=stat($path1);file_put_contents($path1,$wav(7));$beforeHashes=$musicHashCalls;
    $assert('same-stat drift has only the disclosed cache interval',count(Music::playlist())===2&&$musicHashCalls===$beforeHashes&&$error(Music::inspectAttachment(1,true),'music_changed'));
    $expire($cacheFiles,-31);$assert('same-stat drift is rejected after the 30-second cache expires',count(Music::playlist())===1);file_put_contents($path1,$wav(0));unset($musicStatOverride);Music::playlist();
    putenv('APER_MEDIA_DRIVER=r2');putenv('APER_MEDIA_PUBLIC_BASE_URL=https://media.example.test');
    $assert('R2 uses same key with configured domain',Music::playlist()[0]['src']==='https://media.example.test/music/'.$id2.'/original.wav');
    putenv('APER_MEDIA_PUBLIC_BASE_URL=https://x.r2.dev');$assert('invalid storage driver config excludes playback',Music::playlist()===array());
    putenv('APER_MEDIA_DRIVER=local');putenv('APER_MEDIA_PUBLIC_BASE_URL');
    $urlOverride='https://untrusted.example/test.wav';$assert('arbitrary offsite attachment URL excluded',Music::playlist()===array());$urlOverride='';
    $before=get_option(Music::OPTION);$assert('malformed list refuses without replacing old value',$error(Music::savePlaylist(array('https://bad.test/a.mp3')),'music_id')&&get_option(Music::OPTION)===$before);
    $assert('overlong list rejected',$error(Music::savePlaylist(array_fill(0,51,$id1)),'music_list'));
    $denied=array(1);$assert('attachment edit permission required',$error(Music::savePlaylist(array($id1)),'music_track'));$denied=array();
    $posts[1]->post_status='trash';$assert('trashed attachment excluded',count(Music::playlist())===1&&Music::findAttachmentById($id1)===0);$posts[1]->post_status='inherit';
    $meta[3]=$meta[1];$assert('duplicate identities excluded instead of choosing one',Music::findAttachmentById($id1)===0&&count(Music::playlist())===1);$meta[3]=array();
    file_put_contents(get_attached_file(1),$wav(8));touch(get_attached_file(1),time()+1);$assert('same-size byte drift with changed stat fails SHA and public lookup',$error(Music::inspectAttachment(1),'music_changed')&&count(Music::playlist())===1);file_put_contents(get_attached_file(1),$wav(0));touch(get_attached_file(1),time()+2);
    $attach(4,'fake.mp3','not an audio file','audio/mpeg');$assert('renamed arbitrary bytes fail real MIME',$error(Music::registerAttachment(4),'music_mime'));
    $attach(5,'wrong.mp3',$wav(9),'audio/mpeg');$assert('extension/content mismatch rejected',$error(Music::registerAttachment(5),'music_mime'));
    $posts[6]=new WP_Post(6);$files[6]=$temporary.'/outside.wav';file_put_contents($files[6],$wav(2));$assert('outside uploads rejected',$error(Music::registerAttachment(6),'music_path'));
    $posts[7]=new WP_Post(7);$files[7]=$uploads.'/escape.wav';symlink($files[6],$files[7]);$assert('symlink escape rejected',$error(Music::registerAttachment(7),'music_path'));
    $posts[8]=new WP_Post(8);$files[8]='https://example.test/a.wav';$assert('URL not treated as server file',$error(Music::registerAttachment(8),'music_path'));
    $attach(9,'legacy.wav',$wav(3));$meta[9]['_aper_asset_id']=str_repeat('a',64);$assert('old asset namespace cannot become music',$error(Music::registerAttachment(9),'music_namespace'));
    $allowedMimes=array('mp3'=>'audio/mpeg');$assert('site upload MIME policy respected',$error(Music::inspectAttachment(1),'music_mime'));$allowedMimes['wav']='audio/wav';
    Music::savePlaylist(array($id2));
    $snapshot=Music::snapshot();$assert('snapshot is package-ready and has no absolute path',isset($snapshot['playlist'],$snapshot['tracks'])&&!isset($snapshot['tracks'][0]['path']));
    $posts[2]->post_title='<b>Raw title</b>';$meta[2][Music::META_ARTIST]='<i>Raw artist</i>';
    $snapshot=Music::snapshot();$row=array_values(array_filter($snapshot['tracks'],static fn(array $v): bool=>$v['attachment_id']===2))[0];
    $assert('snapshot preserves exact metadata before-images; public output sanitizes',$row['title']==='<b>Raw title</b>'&&$row['artist']==='<i>Raw artist</i>'&&Music::playlist()[0]['title']==='Raw title');
    $attach(10,'中文 音频.wav',$wav(10));$id10=Music::registerAttachment(10);
    $assert('Chinese source metadata respects WP filename sanitizer; original retained',is_string($id10)&&get_post_meta(10,'_aper_source_filename')==='中文-音频.wav'&&is_file($files[10])&&get_post_meta(10,'_wp_attached_file')==='music/'.$id10.'/original.wav');
    $attach(11,'failure.wav',$wav(11));$meta[11]=array('_aper_format'=>'old\\value');$beforeMeta=$meta[11];$beforeFile=get_attached_file(11);$failMeta='_aper_storage_key';$failed=Music::registerAttachment(11);
    $assert('metadata write failure restores original reference and exact metadata',$error($failed,'music_write')&&$meta[11]===$beforeMeta&&get_attached_file(11)===$beforeFile&&$failed->get_error_data()['unrestored_meta']===array());
    $assert('failed registration retains original and records created copy for review',is_file($files[11])&&count($failed->get_error_data()['cleanup_paths'])===1&&is_file($failed->get_error_data()['cleanup_paths'][0]));
    $assert('absent fields delete only written rows; unattempted identity omitted',!metadata_exists('post',11,'_wp_attached_file')&&!metadata_exists('post',11,'_aper_source_sha256')&&!in_array(Music::META_ID,$failed->get_error_data()['attempted_meta'],true));
    $assert('conditional recovery invalidates post metadata cache',count($cacheDeletes)===count($casWrites)&&$casWrites[0]['kind']==='update'&&$casWrites[0]['key']==='_aper_format');
    $attach(15,'unattempted.wav',$wav(15));$failMeta='_aper_source_sha256';
    $onMetaWrite=static function(int $id,string $key):void{if($id===15&&$key==='_aper_source_sha256')$GLOBALS['meta'][15]['_aper_storage_key']='parallel/unattempted.wav';};
    $startWrites=count($writes);$failed=Music::registerAttachment(15);unset($onMetaWrite);
    $assert('failure leaves never-attempted concurrent field untouched',$error($failed,'music_write')&&get_post_meta(15,'_aper_storage_key')==='parallel/unattempted.wav'&&!in_array('_aper_storage_key',$failed->get_error_data()['attempted_meta'],true));
    $assert('never-attempted field receives no forward or rollback write',array_filter(array_slice($writes,$startWrites),static fn(array $w):bool=>($w[2]??'')==='_aper_storage_key')===array()&&array_filter($casWrites,static fn(array $w):bool=>$w['id']===15&&$w['key']==='_aper_storage_key')===array());
    $attach(16,'parallel.wav',$wav(16));$meta[16]['_aper_format']='original-format';$failMeta='_aper_storage_key';
    $onMetaWrite=static function(int $id,string $key):void{if($id===16&&$key==='_aper_storage_key')$GLOBALS['meta'][16]['_aper_format']='parallel-format';};
    $failed=Music::registerAttachment(16);unset($onMetaWrite);
    $assert('attempted field with unknown concurrent value retained and reported',get_post_meta(16,'_aper_format')==='parallel-format'&&in_array('_aper_format',$failed->get_error_data()['unrestored_meta'],true));
    $attach(17,'race.wav',$wav(17));$meta[17]['_aper_format']='original-format';$failMeta='_aper_storage_key';
    $onCas=static function(int $id,string $key):void{if($id===17&&$key==='_aper_format')$GLOBALS['meta'][17]['_aper_format']='WAV';};
    $failed=Music::registerAttachment(17);unset($onCas);
    $assert('atomic predicate preserves even case-only change after recovery read',get_post_meta(17,'_aper_format')==='WAV'&&in_array('_aper_format',$failed->get_error_data()['unrestored_meta'],true));
    $attach(18,'multi-before.wav',$wav(18));$meta[18]['_aper_source_filename']='first.wav';$extraMeta[18]['_aper_source_filename']=array('second.wav');$startWrites=count($writes);$failed=Music::registerAttachment(18);
    $assert('preexisting multivalue conflict stops before any metadata attempt',$error($failed,'music_write')&&$failed->get_error_data()['attempted_meta']===array()&&count($writes)===$startWrites&&get_post_meta(18,'_aper_source_filename',false)===array('first.wav','second.wav'));
    $attach(19,'multi-later.wav',$wav(19));$failMeta='_aper_storage_key';
    $onMetaWrite=static function(int $id,string $key):void{if($id===19&&$key==='_aper_storage_key')$GLOBALS['extraMeta'][19]['_aper_format']=array('parallel-extra');};
    $failed=Music::registerAttachment(19);unset($onMetaWrite);
    $assert('multivalue conflict during failure is preserved without broad delete',get_post_meta(19,'_aper_format',false)===array('wav','parallel-extra')&&in_array('_aper_format',$failed->get_error_data()['unrestored_meta'],true));
    $attach(20,'sanitize spaces.wav',$wav(20));$failMeta='_aper_storage_key';$failed=Music::registerAttachment(20);
    $assert('sanitized expected filename is recognized and safely removed on rollback',$error($failed,'music_write')&&$failed->get_error_data()['unrestored_meta']===array()&&!metadata_exists('post',20,'_aper_source_filename'));
    $attach(21,'restored-elsewhere.wav',$wav(21));$meta[21]['_aper_format']='original-format';$failMeta='_aper_storage_key';
    $onMetaWrite=static function(int $id,string $key):void{if($id===21&&$key==='_aper_storage_key')$GLOBALS['meta'][21]['_aper_format']='original-format';};
    $failed=Music::registerAttachment(21);unset($onMetaWrite);
    $assert('field already equal to exact before-image is not rewritten',get_post_meta(21,'_aper_format')==='original-format'&&$failed->get_error_data()['unrestored_meta']===array()&&array_filter($casWrites,static fn(array $w):bool=>$w['id']===21&&$w['key']==='_aper_format')===array());
    $attach(22,'row-replaced.wav',$wav(22));$meta[22]['_aper_format']='original-format';$failMeta='_aper_storage_key';
    $onCas=static function(int $id,string $key):void{if($id===22&&$key==='_aper_format')$GLOBALS['metaIds'][22]['_aper_format'][0]=(string)++$GLOBALS['nextMetaId'];};
    $failed=Music::registerAttachment(22);unset($onCas);
    $assert('same-value replacement row with a new meta ID is never overwritten',get_post_meta(22,'_aper_format')==='wav'&&in_array('_aper_format',$failed->get_error_data()['unrestored_meta'],true));
    $attach(23,'cas-write-failure.wav',$wav(23));$meta[23]['_aper_format']='original-format';$failMeta='_aper_storage_key';$failCas=true;$failed=Music::registerAttachment(23);
    $assert('SQL failure is reported without falsely claiming full restoration',get_post_meta(23,'_aper_format')==='wav'&&in_array('_aper_format',$failed->get_error_data()['unrestored_meta'],true));
    $attach(12,'collision.wav',$wav(12));$sha12=hash_file('sha256',$files[12]);mkdir($uploads.'/music/'.$sha12);$collision=$uploads.'/music/'.$sha12.'/original.wav';file_put_contents($collision,'do not overwrite');$beforeWrites=count($writes);
    $assert('existing canonical collision never overwritten',$error(Music::registerAttachment(12),'music_copy')&&file_get_contents($collision)==='do not overwrite'&&count($writes)===$beforeWrites);
    $attach(13,'link-target.wav',$wav(13));$sha13=hash_file('sha256',$files[13]);mkdir($uploads.'/music/'.$sha13);symlink($files[13],$uploads.'/music/'.$sha13.'/original.wav');
    $assert('canonical file symlink rejected',$error(Music::registerAttachment(13),'music_path'));
    $attach(14,'link-directory.wav',$wav(14));$sha14=hash_file('sha256',$files[14]);symlink($temporary,$uploads.'/music/'.$sha14);
    $assert('canonical directory symlink escape rejected',$error(Music::registerAttachment(14),'music_copy')&&!file_exists($temporary.'/original.wav'));
    $realUploads=$uploads;symlink($uploads,$temporary.'/uploads-link');$uploads=$temporary.'/uploads-link';
    $assert('configured uploads root symlink rejected',$error(Music::inspectAttachment(1),'music_path'));$uploads=$realUploads;
    $assert('explicit empty save clears ordered playlist',Music::savePlaylist(array())===true&&Music::playlist()===array());
} catch (Throwable $exception) { $failure=$exception->getMessage(); }
finally {
    putenv('APER_MEDIA_DRIVER');putenv('APER_MEDIA_PUBLIC_BASE_URL');
    $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temporary,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($iterator as $entry){$entry->isDir()&&!$entry->isLink()?rmdir($entry->getPathname()):unlink($entry->getPathname());}rmdir($temporary);
}
echo json_encode(array('scope'=>'Pure WP stubs; temporary self-generated bytes; no WP bootstrap/database', 'checks'=>$checks,'failure'=>$failure,'temporaryRemoved'=>!file_exists($temporary)),JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT).PHP_EOL;
exit($failure===null?0:1);
}
