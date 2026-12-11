<?php
// Actual ThinkPHP File cache and actual plugin methods, no AppInit/DB/provider.
$options=getopt('', ['vendor:', 'source:', 'work:', 'worker:', 'expected:']);
function ckRate($ok,$msg){if(!$ok)throw new RuntimeException($msg);}
$work=$options['work'];ckRate(strpos($work,'/srv/006idc-tests/')===0,'isolated test root only');
if(!isset($options['worker']))ckRate(!file_exists($work)&&mkdir($work,0700,true),'fresh test work');
require $options['vendor'].'/autoload.php';
$app=new think\App(dirname($options['vendor']).'/');$app->setRuntimePath($work.'/runtime/');
if(!is_dir($work.'/runtime/'))mkdir($work.'/runtime/',0700,true);
$GLOBALS['rateApp']=$app;function app(){return $GLOBALS['rateApp'];}
$app->config->set(['default'=>'rate_test','stores'=>['rate_test'=>['type'=>'File','path'=>$work.'/cache/','expire'=>120,'cache_subdir'=>true,'data_compress'=>false]]],'cache');
$app->instance('cache',new think\Cache($app));
ckRate(get_class(think\facade\Cache::store())==='think\\cache\\driver\\File','actual File driver');
require dirname($options['source']).'/../service/GeetestValidator.php';require $options['source'];
$_SERVER['REMOTE_ADDR']='203.0.113.10';$_SERVER['HTTP_USER_AGENT']='A';$_SERVER['HTTP_X_FORWARDED_FOR']='198.51.100.10';
$logic=new captcha\geetest_captcha\logic\GeetestCaptchaLogic();
$rate=new ReflectionMethod($logic,'rateLimitExceeded');$rate->setAccessible(true);
$hash=new ReflectionMethod($logic,'clientHash');$hash->setAccessible(true);
if(isset($options['worker'])){
 $_SERVER['REMOTE_ADDR']='198.51.100.10';$_SERVER['HTTP_USER_AGENT']='CONCURRENT-'.$options['worker'];
 $deadline=microtime(true)+20;while(!file_exists($work.'/go')&&microtime(true)<$deadline)usleep(1000);
 ckRate(file_exists($work.'/go'),'worker barrier');echo $rate->invoke($logic,'concurrent_issue','front',20)?'0':'1';exit;
}
$bucket=(int)floor(time()/60);$accepted=0;$binding=[];
foreach(['A','B','C']as$ua){$_SERVER['HTTP_USER_AGENT']=$ua;$binding[]=$hash->invoke($logic);for($i=0;$i<21;$i++)if(!$rate->invoke($logic,'issue','front',20))$accepted++;}
$expected=(int)($options['expected']??20);ckRate($accepted===$expected,'UA aggregate expected '.$expected.' got '.$accepted);ckRate(count(array_unique($binding))===3,'challenge UA binding retained');
if($expected===60){echo json_encode(['result'=>'OLD_REPRODUCED','accepted'=>$accepted]);exit;}
ckRate(!$rate->invoke($logic,'verify','front',20),'verify separate budget');ckRate(!$rate->invoke($logic,'issue','admin',20),'admin separate budget');
$_SERVER['HTTP_X_FORWARDED_FOR']='203.0.113.20';ckRate($rate->invoke($logic,'issue','front',20),'untrusted forwarded header cannot reset');
$_SERVER['REMOTE_ADDR']='203.0.113.20';ckRate(!$rate->invoke($logic,'issue','front',20),'independent IP positive');
$proxy=new captcha\geetest_captcha\logic\GeetestCaptchaLogic(['trusted_proxies'=>'127.0.0.1/32']);
$_SERVER['REMOTE_ADDR']='127.0.0.1';$_SERVER['HTTP_X_FORWARDED_FOR']='203.0.113.10';$_SERVER['HTTP_USER_AGENT']='A';
for($i=0;$i<20;$i++)ckRate(!$rate->invoke($proxy,'proxy_issue','front',20),'trusted proxy client quota');
$_SERVER['HTTP_USER_AGENT']='B';ckRate($rate->invoke($proxy,'proxy_issue','front',20),'trusted proxy changing UA blocked');
$_SERVER['HTTP_X_FORWARDED_FOR']='203.0.113.20';ckRate(!$rate->invoke($proxy,'proxy_issue','front',20),'trusted proxy second client positive');
// Precreate exact File cache parent; no mkdir races counted as rate outcomes.
$key='v10_geetest_rate_concurrent_issue_front_'.substr(hash('sha256','198.51.100.10'),0,32).'_'.$bucket;ckRate(think\facade\Cache::set($key,0,120),'preseed');
$children=[];
for($i=0;$i<32;$i++){
 $cmd=[PHP_BINARY,__FILE__,'--vendor='.$options['vendor'],'--source='.$options['source'],'--work='.$work,'--worker='.$i];
 $p=proc_open(implode(' ',array_map('escapeshellarg',$cmd)),[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);ckRate(is_resource($p),'worker');$children[]=[$p,$pipes];
}
file_put_contents($work.'/go','1');$total=0;
foreach($children as$c){$out=stream_get_contents($c[1][1]);$err=stream_get_contents($c[1][2]);fclose($c[1][1]);fclose($c[1][2]);ckRate(proc_close($c[0])===0&&in_array($out,['0','1'],true),'worker failed '.$err);$total+=(int)$out;}
ckRate($bucket===(int)floor(time()/60),'minute boundary; discard result and retry with fresh work');ckRate($total===20,'concurrent varying UA total exactly20');
echo json_encode(['result'=>'PASS','php'=>PHP_VERSION,'cache'=>'actual ThinkPHP File','ua_shared_budget'=>$accepted,'concurrent32_varying_ua_accepted'=>$total,'spoofed_forwarded_ignored'=>true,'trusted_proxy_clients_separate'=>true,'action_scope_separate'=>true,'challenge_UA_binding_preserved'=>true,'database_provider_production_called'=>false]);
