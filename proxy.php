<?php
/* [CC-WALLET_ROT-SUPPORT-203]
Verify an unknown proxy through its public proxyInfo response before recording it as a candidate.
Base: - Derived from CC-WALLET_ROT-SUPPORT-202
Changes:
- [CC-WALLET_ROT-SUPPORT-203] Verify non-OK proxyHello senders with one bounded HTTPS proxyInfo request
- Record verified routeableRots instead of the coverage claimed by an unapproved sender
- Keep existing OK proxies on their unchanged direct update path
- Leave final candidate approval to the bootstrap operator
- [CC-WALLET_ROT-SUPPORT-202] Define one canonical sourceId matching this source header
- Include sourceId in proxyInfo without changing protocol 1 or exposing private configuration
- Preserve hourly Payments telemetry and all CC-WALLET_ROT-SUPPORT-201 behavior
- [CC-WALLET_ROT-SUPPORT-201] Accept and store a bounded rotVersion supplied by new ROT releases
- Preserve compatibility with existing registrations and ROTs that omit rotVersion
- [CC-WALLET_ROT-SUPPORT-147] Distinguish ROT-ID/IP conflicts, capacity limits and per-IP limits in registration responses
- Preserve REGISTRATION_LIMIT, HTTP 429, admission decisions and failure/cooldown handling
- [CC-WALLET-V2-008] Acknowledge and discard self-consistent hourly reports that cannot be retained
- Keep transient bootstrap storage failures retryable and preserve bounded rejection evidence
- Allow existing proxies to clear blocked queues without requiring a proxy-side upgrade
- [CC-WALLET-V2-004] Accept the complete validated coverage report from an approved proxy
- Preserve the existing proxy-directory protocol for ROT, wallet and monitor consumers
- [CC-WALLET-V2-003] Register legacy-only PAK protocol parameters and its height-1000000 chain anchor
- Separate known coin protocols from operator-accepted coins so PAK requires explicit activation
- Recognize Pakcoin domains only when PAK is included in acceptedCoins
- [CC-WALLET-V2-002] Validate canonical CDN P2WPKH recipients in zero-confirmation and history responses
- Keep wallet-owned state addresses legacy-only and keep AUR native SegWit disabled
*/

/* The configuration path itself remains fixed because it cannot be configured from inside that file. */
define('CC_PROXY_SOURCE_ID','CC-WALLET_ROT-SUPPORT-203');
define('CC_PROXY_DATA_DIR',dirname(__DIR__).'/CC-PROXY');
define('CC_PROXY_ALLOW_HTTP_REGISTRATION',false);
define('CC_PROXY_DIRECTORY_MAX',10);
define('CC_PROXY_PENDING_MAX',100);
define('CC_PROXY_BOOTSTRAP_URL','https://wallet.communitycoins.org/proxy.php');
define('CC_PROXY_DIRECTORY_REPORT_RETRY',60);
define('CC_PROXY_DIRECTORY_CACHE_SECONDS',3600);
define('CC_PROXY_NETWORK_METRIC_VERSION',1);
define('CC_PROXY_NETWORK_HOUR_MAX_BYTES',16384);
define('CC_PROXY_NETWORK_LOG_RETENTION_DAYS',7);
define('CC_PROXY_NETWORK_REJECTION_MAX_BYTES',1048576);
define('CC_PROXY_XHELP_MAX_BYTES',4096);
define('CC_PROXY_XHELP_REPORT_RETRY',60);

$maxHeightLag=3;
$maxZeroConfirmationObservers=3;
$coinProtocols=[
    'EFL'=>['p2pkhVersion'=>48,'anchorHeight'=>3280000,'anchorHash'=>'b03d18130e7e32f988db22ac9e68d3c8e3871566d0c1e08af7d0b12c35b8ca94'],
    'AUR'=>['p2pkhVersion'=>23,'anchorHeight'=>5830000,'anchorHash'=>'dcbf0168d678c0ec57d834475920d4e19cc99d68e7fa5148fb692570a549b090'],
    'CDN'=>['p2pkhVersion'=>28,'bech32Hrp'=>'cdn','anchorHeight'=>600000,'anchorHash'=>'26e6c26b9a5eed6e85867dfd48cf6a6f276686dd40d91bdc07f5056103011b31'],
    'DEM'=>['p2pkhVersion'=>53,'anchorHeight'=>1390000,'anchorHash'=>'000000000000032ea2e46fcd5b6f99773cfd1f104a9203eedc195f3820526cfe'],
    'PAK'=>['p2pkhVersion'=>55,'anchorHeight'=>1000000,'anchorHash'=>'c80d12187a4a7b241b9fc4bd3a0f03f98a2ad5fc70a7efcd57d88bf1d1027eb3'],
    'MAZA'=>['p2pkhVersion'=>50,'anchorHeight'=>3062000,'anchorHash'=>'000000000000001154f57afb2adc3ac2db71cf43a27fbf53060946be273be751']
];

function configurationList($value) {
    return is_array($value) && (count($value)===0 || array_keys($value)===range(0,count($value)-1));
}

function configurationKeys(array $value,array $required,array $optional=[]) {
    $actual=array_keys($value);
    $allowed=array_merge($required,$optional);
    foreach ($required as $key) {if (!array_key_exists($key,$value)) {return false;}}
    foreach ($actual as $key) {if (!in_array($key,$allowed,true)) {return false;}}
    return true;
}

function configurationTicker($value) {
    if (!is_string($value)) {return false;}
    $ticker=strtoupper(trim($value));
    return preg_match('/^[A-Z0-9]{2,10}$/',$ticker)?$ticker:false;
}

function configurationAcceptedCoins($value,array $protocols) {
    if (!configurationList($value) || count($value)<1 || count($value)>count($protocols)) {return false;}
    $accepted=[];
    foreach ($value as $ticker) {
        $coin=configurationTicker($ticker);
        if ($coin===false || !isset($protocols[$coin]) || isset($accepted[$coin])) {return false;}
        $accepted[$coin]=true;
    }
    return $accepted;
}

function validatedServerName($value) {
    $serverName=is_string($value)?strtolower(trim($value)):'';
    return preg_match('/^(?=.{3,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/',$serverName)?$serverName:false;
}

function serverNameMatchesDomain($serverName,$domain) {
    if (!is_string($serverName) || !is_string($domain) || $serverName==='' || $domain==='') {return false;}
    $suffix='.'.$domain;
    return $serverName===$domain || substr($serverName,-strlen($suffix))===$suffix;
}

function primaryCoinForServerName($serverName,array $protocols) {
    $domains=[
        'egulden.org'=>'EFL',
        'e-gulden.org'=>'EFL',
        'auroracoin.is'=>'AUR',
        'canadaecoin.ca'=>'CDN',
        'ourcoin.ca'=>'CDN',
        'deutsche-emark.org'=>'DEM',
        'pakcoin.io'=>'PAK',
        'pakcoin.org'=>'PAK'
    ];
    foreach ($domains as $domain=>$coin) {
        if (isset($protocols[$coin]) && serverNameMatchesDomain($serverName,$domain)) {return $coin;}
    }
    return isset($protocols['AUR'])?'AUR':array_keys($protocols)[0];
}

function loadOperatorConfiguration($path,array &$protocols,$serverName,&$error) {
    $error='';
    $jsonValid=true;
    if (!is_string($path) || $path==='') {$error='OPERATOR_CONFIGURATION_INVALID';return false;}
    if (is_file($path) && !is_link($path)) {
        $permissions=@fileperms($path);
        $size=@filesize($path);
        if (!is_int($permissions) || ($permissions&0022)!==0 || !is_int($size) || $size<2 || $size>16384) {$error='OPERATOR_CONFIGURATION_INVALID';return false;}
        $raw=@file_get_contents($path);
        $value=is_string($raw)?json_decode($raw,true):null;
        $jsonValid=is_string($raw) && json_last_error()===JSON_ERROR_NONE;
    } elseif (file_exists($path) || is_link($path)) {
        $error='OPERATOR_CONFIGURATION_INVALID';
        return false;
    } else {
        $value=['schemaVersion'=>1];
    }
    $required=['schemaVersion'];
    $optional=['bootstrapUrl','primaryCoin','publicUrl','acceptedCoins','acceptsRegistrations','registrationCapacity','primaryReserve','pinnedLegacyRots'];
    if (!$jsonValid || !is_array($value) || !configurationKeys($value,$required,$optional) || $value['schemaVersion']!==1) {$error='OPERATOR_CONFIGURATION_INVALID';return false;}

    $acceptedInput=array_key_exists('acceptedCoins',$value)?$value['acceptedCoins']:['EFL','AUR','CDN','DEM'];
    $accepted=configurationAcceptedCoins($acceptedInput,$protocols);
    if ($accepted===false) {$error='OPERATOR_CONFIGURATION_INVALID';return false;}
    $acceptedProtocols=array_intersect_key($protocols,$accepted);
    $primary=array_key_exists('primaryCoin',$value)?configurationTicker($value['primaryCoin']):primaryCoinForServerName($serverName,$acceptedProtocols);
    $acceptsRegistrations=isset($value['acceptsRegistrations'])?$value['acceptsRegistrations']:true;
    $registrationCapacity=isset($value['registrationCapacity'])?$value['registrationCapacity']:100;
    $primaryReserve=isset($value['primaryReserve'])?$value['primaryReserve']:20;
    if ($primary===false || !isset($accepted[$primary]) || !is_bool($acceptsRegistrations) || !is_int($registrationCapacity) || $registrationCapacity<1 || $registrationCapacity>10000 || !is_int($primaryReserve) || $primaryReserve<0 || $primaryReserve>$registrationCapacity) {$error='OPERATOR_CONFIGURATION_INVALID';return false;}

    $bootstrapInput=array_key_exists('bootstrapUrl',$value)?$value['bootstrapUrl']:CC_PROXY_BOOTSTRAP_URL;
    $bootstrapUrl=normalizeDirectoryProxyUrl($bootstrapInput);
    $bootstrapId=$bootstrapUrl===false?false:parse_url($bootstrapUrl,PHP_URL_HOST);
    $publicUrl=array_key_exists('publicUrl',$value)?normalizeDirectoryProxyUrl($value['publicUrl']):null;
    if ($bootstrapUrl===false || !is_string($bootstrapId) || $bootstrapId==='' || array_key_exists('publicUrl',$value) && $publicUrl===false) {$error='OPERATOR_CONFIGURATION_INVALID';return false;}

    $legacyConfiguration=isset($value['pinnedLegacyRots'])?$value['pinnedLegacyRots']:[];
    if (!is_array($legacyConfiguration) || (configurationList($legacyConfiguration) && count($legacyConfiguration)>0)) {$error='OPERATOR_CONFIGURATION_INVALID';return false;}
    $pinned=[];
    $endpoints=[];
    foreach ($legacyConfiguration as $ticker=>$entries) {
        $coin=configurationTicker($ticker);
        if ($coin===false || $coin!==$ticker || !isset($accepted[$coin]) || !configurationList($entries) || count($entries)>16) {$error='OPERATOR_CONFIGURATION_INVALID';return false;}
        $pinned[$coin]=[];
        foreach ($entries as $position=>$entry) {
            if (!is_array($entry) || !configurationKeys($entry,['nickname','host','port'],['observerPriority']) || !is_string($entry['nickname']) || !preg_match('/^[A-Za-z0-9._-]{1,32}$/',$entry['nickname']) || !is_string($entry['host']) || filter_var($entry['host'],FILTER_VALIDATE_IP)===false || !is_int($entry['port']) || $entry['port']<1 || $entry['port']>65535) {$error='OPERATOR_CONFIGURATION_INVALID';return false;}
            $priority=isset($entry['observerPriority'])?$entry['observerPriority']:$position;
            $endpoint=$coin.'|'.$entry['host'].'|'.$entry['port'];
            if (!is_int($priority) || $priority<0 || $priority>10000 || isset($endpoints[$endpoint])) {$error='OPERATOR_CONFIGURATION_INVALID';return false;}
            $endpoints[$endpoint]=true;
            $pinned[$coin][]=['rotId'=>'pinned-'.substr(hash('sha256',$endpoint),0,24),'nickname'=>$entry['nickname'],'host'=>$entry['host'],'port'=>$entry['port'],'status'=>'READY','protocol'=>0,'trustedSeed'=>true,'observerPriority'=>$priority];
        }
    }
    foreach (array_keys($accepted) as $coin) {if (!isset($pinned[$coin])) {$pinned[$coin]=[];}}

    return [
        'bootstrapUrl'=>$bootstrapUrl,
        'bootstrapId'=>strtolower($bootstrapId),
        'publicUrl'=>$publicUrl,
        'primaryCoin'=>$primary,
        'acceptedCoins'=>array_keys($accepted),
        'acceptsRegistrations'=>$acceptsRegistrations,
        'registrationCapacity'=>$registrationCapacity,
        'primaryReserve'=>$primaryReserve,
        'pinnedLegacyRots'=>$pinned
    ];
}

$configuredServerName=validatedServerName(isset($_SERVER['SERVER_NAME'])?$_SERVER['SERVER_NAME']:'');
$operatorConfigurationError='';
$operatorConfiguration=loadOperatorConfiguration(CC_PROXY_DATA_DIR.'/operator-config.json',$coinProtocols,$configuredServerName,$operatorConfigurationError);
$coinConfiguration=[];
if (is_array($operatorConfiguration)) {
    foreach ($operatorConfiguration['acceptedCoins'] as $coin) {
        $coinConfiguration[$coin]=['versionByte'=>$coinProtocols[$coin]['p2pkhVersion'],'bech32Hrp'=>isset($coinProtocols[$coin]['bech32Hrp'])?$coinProtocols[$coin]['bech32Hrp']:null,'legacyRots'=>$operatorConfiguration['pinnedLegacyRots'][$coin]];
    }
}

$configuredPublicUrl=is_array($operatorConfiguration)?$operatorConfiguration['publicUrl']:null;
if ($configuredPublicUrl===null) {$configuredOrigin=$configuredServerName===false?false:'https://'.$configuredServerName;}
else {$configuredOrigin=$configuredPublicUrl===false?false:substr($configuredPublicUrl,0,-strlen('/proxy.php'));}
$configuredOrigin=normalizedOrigin($configuredOrigin);
if ($configuredOrigin===false || strpos($configuredOrigin,'https://')!==0) {$configuredOrigin=false;}
if ($configuredPublicUrl===null) {$configuredPublicUrl=$configuredOrigin===false?false:$configuredOrigin.'/proxy.php';}
$configuredProxyId=$configuredPublicUrl===false?false:parse_url($configuredPublicUrl,PHP_URL_HOST);
if (!is_string($configuredProxyId) || !preg_match('/^[A-Za-z0-9._-]{3,64}$/',$configuredProxyId)) {$configuredProxyId=false;}
if (is_array($operatorConfiguration) && ($configuredOrigin===false || $configuredPublicUrl===false || $configuredProxyId===false)) {$operatorConfigurationError='OPERATOR_CONFIGURATION_INVALID';}
$configuredDataDirectory=CC_PROXY_DATA_DIR;
if (!is_string($configuredDataDirectory) || $configuredDataDirectory==='' || $configuredDataDirectory[0]!=='/' || strpos($configuredDataDirectory,"\0")!==false) {$configuredDataDirectory=false;}
if ($configuredDataDirectory!==false) {$configuredDataDirectory=rtrim($configuredDataDirectory,'/');}
if ($configuredDataDirectory==='') {$configuredDataDirectory=false;}
$configuredPrimaryCoin=is_array($operatorConfiguration)?$operatorConfiguration['primaryCoin']:false;
$configuredBootstrapId=is_array($operatorConfiguration)?$operatorConfiguration['bootstrapId']:false;
$configuredBootstrapUrl=is_array($operatorConfiguration)?$operatorConfiguration['bootstrapUrl']:false;
$configuredInitialCoin=$configuredPrimaryCoin===false?'EFL':$configuredPrimaryCoin;
$configuredInitialVersion=isset($coinProtocols[$configuredInitialCoin])?$coinProtocols[$configuredInitialCoin]['p2pkhVersion']:48;
$configuredInitialBech32Hrp=isset($coinProtocols[$configuredInitialCoin]['bech32Hrp'])?$coinProtocols[$configuredInitialCoin]['bech32Hrp']:null;

$rots=[];
$gateway=[
    'proxyId'=>$configuredProxyId,
    'coin'=>$configuredInitialCoin,
    'versionByte'=>$configuredInitialVersion,
    'bech32Hrp'=>$configuredInitialBech32Hrp,
    'maxAddresses'=>51,
    'maxZeroConfirmationObservers'=>$maxZeroConfirmationObservers,
    'maxRequestBytes'=>65536,
    'maxRawTransactionHex'=>65000,
    'maxStateResponseBytes'=>2097152,
    'maxHistoryResponseBytes'=>2097152,
    'maxTransactionResponseBytes'=>16384,
    'connectTimeout'=>1.0,
    'stateReadTimeout'=>3,
    'historyReadTimeout'=>30,
    'transactionReadTimeout'=>8,
    'statusReadTimeout'=>5,
    'registrationLifetime'=>3600,
    'registrationRetention'=>86400,
    'statusFreshness'=>600,
    'primaryCoin'=>$configuredPrimaryCoin,
    'maxHeightLag'=>$maxHeightLag,
    'maxActiveRegistrations'=>is_array($operatorConfiguration)?$operatorConfiguration['registrationCapacity']:1,
    'primaryReserve'=>is_array($operatorConfiguration)?$operatorConfiguration['primaryReserve']:0,
    'maxActiveRegistrationsPerIp'=>16,
    'timestampTolerance'=>120,
    'quarantineSeconds'=>3600,
    'dataDirectory'=>$configuredDataDirectory,
    'manifestFile'=>$configuredDataDirectory===false?false:$configuredDataDirectory.'/registry.json',
    'admissionLock'=>$configuredDataDirectory===false?false:$configuredDataDirectory.'/admission.lock',
    'ipFailuresFile'=>$configuredDataDirectory===false?false:$configuredDataDirectory.'/ip-failures.json',
    'coinsDirectory'=>$configuredDataDirectory===false?false:$configuredDataDirectory.'/coins',
    'origin'=>$configuredOrigin,
    'publicUrl'=>$configuredPublicUrl,
    'acceptsRegistrations'=>is_array($operatorConfiguration) && $operatorConfiguration['acceptsRegistrations']===true,
    'bootstrapId'=>$configuredBootstrapId,
    'bootstrapUrl'=>$configuredBootstrapUrl,
    'directoryMax'=>CC_PROXY_DIRECTORY_MAX,
    'directoryPendingMax'=>CC_PROXY_PENDING_MAX,
    'operatorConfigurationError'=>$operatorConfigurationError,
    'proxyDirectoryFile'=>$configuredDataDirectory===false?false:$configuredDataDirectory.'/proxy-directory.json',
    'proxyDirectoryLock'=>$configuredDataDirectory===false?false:$configuredDataDirectory.'/proxy-directory.lock',
    'proxyDirectoryReport'=>$configuredDataDirectory===false?false:$configuredDataDirectory.'/proxy-directory.report',
    'xHelpSource'=>__DIR__.'/tweets.json',
    'xHelpReport'=>$configuredDataDirectory===false?false:$configuredDataDirectory.'/xhelp.report',
    'xHelpDirectory'=>$configuredDataDirectory===false?false:$configuredDataDirectory.'/xhelp',
    'legacyProxyCandidatesFile'=>$configuredDataDirectory===false?false:$configuredDataDirectory.'/proxy-candidates.json',
    'legacyNetworkLog'=>$configuredDataDirectory===false?false:$configuredDataDirectory.'/network.log',
    'networkLogDirectory'=>$configuredDataDirectory===false?false:$configuredDataDirectory.'/network-logs',
    'networkLogCleanup'=>$configuredDataDirectory===false?false:$configuredDataDirectory.'/network-log.cleanup',
    'networkHourDirectory'=>$configuredDataDirectory===false?false:$configuredDataDirectory.'/network-hours',
    'networkHour'=>$configuredDataDirectory===false?false:$configuredDataDirectory.'/network.hour',
    'networkInbox'=>$configuredDataDirectory===false?false:$configuredDataDirectory.'/network-inbox',
    'networkHealth'=>$configuredDataDirectory===false?false:$configuredDataDirectory.'/network.health'
];
$networkEvent=null;
$requestDeadline=null;
$directoryReportSuccessDigest=null;

function canonicalCoin($value) {
    global $coinConfiguration;

    if (!is_string($value)) {
        return false;
    }
    $coin=strtoupper(trim($value));
    return isset($coinConfiguration[$coin])?$coin:false;
}

function validateRegistryConfiguration(&$error) {
    global $gateway;

    $error='';
    if ($gateway['proxyId']===false) {
        $error='PROXY_ID_NOT_CONFIGURED';
        return false;
    }
    $directory=$gateway['dataDirectory'];
    if ($directory===false) {
        $error='DATA_DIRECTORY_NOT_CONFIGURED';
        return false;
    }
    if (!is_dir($directory) && !@mkdir($directory,0700,true) && !is_dir($directory)) {
        $error='REGISTRY_DIRECTORY_UNAVAILABLE';
        return false;
    }
    $resolvedDirectory=realpath($directory);
    $documentRoot=isset($_SERVER['DOCUMENT_ROOT'])?realpath($_SERVER['DOCUMENT_ROOT']):false;
    if ($resolvedDirectory===false || $documentRoot===false) {
        $error='REGISTRY_PATH_UNVERIFIED';
        return false;
    }
    $resolvedDirectory=rtrim(str_replace('\\','/',$resolvedDirectory),'/');
    $documentRoot=rtrim(str_replace('\\','/',$documentRoot),'/');
    if ($resolvedDirectory===$documentRoot || strpos($resolvedDirectory,$documentRoot.'/')===0) {
        $error='REGISTRY_INSIDE_WEBROOT';
        return false;
    }
    if (!is_writable($resolvedDirectory)) {
        $error='REGISTRY_DIRECTORY_UNAVAILABLE';
        return false;
    }
    @chmod($resolvedDirectory,0700);
    return true;
}

function createPrivateDirectory($path,&$error) {
    if (!is_dir($path) && !@mkdir($path,0700,true) && !is_dir($path)) {
        $error='REGISTRY_DIRECTORY_UNAVAILABLE';
        return false;
    }
    @chmod($path,0700);
    if (!is_writable($path)) {
        $error='REGISTRY_DIRECTORY_UNAVAILABLE';
        return false;
    }
    return true;
}

function createPrivateFile($path,&$error) {
    if ($path===false) {
        $error='REGISTRY_PATH_UNVERIFIED';
        return false;
    }
    if (!is_file($path)) {
        $handle=@fopen($path,'c');
        if ($handle===false) {
            $error='REGISTRY_FILE_UNAVAILABLE';
            return false;
        }
        fclose($handle);
    }
    @chmod($path,0600);
    if (!is_writable($path)) {
        $error='REGISTRY_FILE_UNAVAILABLE';
        return false;
    }
    return true;
}

function writeAll($handle,$value) {
    $length=strlen($value);
    $written=0;
    while ($written<$length) {
        $part=fwrite($handle,substr($value,$written));
        if ($part===false || $part===0) {return false;}
        $written+=$part;
    }
    return true;
}

function atomicWriteRaw($path,$raw,&$error) {
    $directory=dirname($path);
    if (!createPrivateDirectory($directory,$error)) {return false;}
    try {
        $suffix=bin2hex(random_bytes(8));
    } catch (Exception $exception) {
        $error='REGISTRY_TEMP_NAME_FAILED';
        return false;
    }
    $temporary=$directory.'/.'.basename($path).'.tmp.'.getmypid().'.'.$suffix;
    $handle=@fopen($temporary,'x');
    if ($handle===false) {
        $error='REGISTRY_TEMP_UNAVAILABLE';
        return false;
    }
    @chmod($temporary,0600);
    $written=writeAll($handle,$raw) && fflush($handle);
    fclose($handle);
    if (!$written || !@rename($temporary,$path)) {
        @unlink($temporary);
        $error='REGISTRY_WRITE_FAILED';
        return false;
    }
    @chmod($path,0600);
    return true;
}

function atomicWriteJson($path,$value,&$error) {
    $encoded=json_encode($value,JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT);
    if ($encoded===false) {
        $error='REGISTRY_ENCODE_FAILED';
        return false;
    }
    return atomicWriteRaw($path,$encoded."\n",$error);
}

function networkSummaryFields() {
    return ['version','hourUTC','coveredSeconds','logLines','walletRequests','walletOk','walletErrors','walletInBytes','walletOutBytes','directoryRequests','directoryCacheHits','directoryCentralFetches','directoryCentralErrors','rotRegistrations','rotRegistrationErrors','rotRegistrationInBytes','rotRegistrationOutBytes','rotStatusRequests','rotStatusBytes','rotCalls','rotInBytes','rotOutBytes','centralRequests','centralErrors','centralInBytes','centralOutBytes'];
}

function networkCoinFields() {
    return ['coin','walletRequests','walletOk','walletErrors','walletInBytes','walletOutBytes','fullState','deltaState','zeroConfirmationRequests','broadcastAttempts','broadcastOk','broadcastErrors','rotCalls','rotOk','rotErrors','rotTimeouts','rotInBytes','rotOutBytes'];
}

function networkMetricDefinition() {
    return 'summary|'.implode('|',networkSummaryFields())."\n".'coin|'.implode('|',networkCoinFields())."\n";
}

function ensureImmutableDefinition($path,$definition,&$error) {
    if (is_link($path)) {$error='NETWORK_METRIC_DEFINITION_CONFLICT';return false;}
    if (is_file($path)) {
        $existing=@file_get_contents($path);
        if (is_string($existing) && hash_equals($definition,$existing)) {return true;}
        $error='NETWORK_METRIC_DEFINITION_CONFLICT';
        return false;
    }
    if (file_exists($path)) {$error='NETWORK_METRIC_DEFINITION_CONFLICT';return false;}
    $directory=dirname($path);
    if (!createPrivateDirectory($directory,$error)) {return false;}
    try {
        $suffix=bin2hex(random_bytes(8));
    } catch (Exception $exception) {
        $error='NETWORK_METRIC_DEFINITION_TEMP_NAME_FAILED';
        return false;
    }
    $temporary=$directory.'/.'.basename($path).'.tmp.'.getmypid().'.'.$suffix;
    $handle=@fopen($temporary,'x');
    if ($handle===false) {
        $error='NETWORK_METRIC_DEFINITION_UNAVAILABLE';
        return false;
    }
    @chmod($temporary,0600);
    $written=writeAll($handle,$definition) && fflush($handle);
    fclose($handle);
    if (!$written) {
        @unlink($temporary);
        $error='NETWORK_METRIC_DEFINITION_WRITE_FAILED';
        return false;
    }
    if (@link($temporary,$path)) {
        @chmod($path,0600);
        @unlink($temporary);
        return true;
    }
    @unlink($temporary);
    if (is_link($path)) {$error='NETWORK_METRIC_DEFINITION_CONFLICT';return false;}
    $existing=is_file($path)?@file_get_contents($path):false;
    if (is_string($existing) && hash_equals($definition,$existing)) {return true;}
    $error=file_exists($path)?'NETWORK_METRIC_DEFINITION_CONFLICT':'NETWORK_METRIC_DEFINITION_UNAVAILABLE';
    return false;
}

function ensureNetworkMetricDefinition(&$error) {
    global $gateway;

    if ($gateway['proxyId']!==$gateway['bootstrapId']) {return true;}
    if (!createPrivateDirectory($gateway['networkInbox'],$error)) {return false;}
    $directory=$gateway['networkInbox'].'/versions';
    if (!createPrivateDirectory($directory,$error)) {return false;}
    $path=$directory.'/version.'.CC_PROXY_NETWORK_METRIC_VERSION;
    $definition=networkMetricDefinition();
    return ensureImmutableDefinition($path,$definition,$error);
}

function warnTelemetry($error) {
    static $reported=[];

    $warning=is_string($error) && $error!==''?preg_replace('/[^A-Z0-9_:-]/','_',strtoupper($error)):'TELEMETRY_UNAVAILABLE';
    $warning=substr($warning,0,96);
    if (isset($reported[$warning])) {return;}
    $reported[$warning]=true;
    @error_log('CC-WALLET proxy telemetry: '.$warning);
}

function initializeTelemetryStorage(&$error) {
    global $gateway;

    $error='';
    $failures=[];
    $candidate='';
    if (!createPrivateDirectory($gateway['networkLogDirectory'],$candidate)) {$failures[]='NETWORK_LOG_DIRECTORY_UNAVAILABLE';}
    $candidate='';
    if (!createPrivateDirectory($gateway['networkHourDirectory'],$candidate)) {$failures[]='NETWORK_HOUR_DIRECTORY_UNAVAILABLE';}
    $candidate='';
    if (!createPrivateFile($gateway['networkLogCleanup'],$candidate)) {$failures[]='NETWORK_LOG_CLEANUP_UNAVAILABLE';}
    $candidate='';
    if (!createPrivateFile($gateway['networkHour'],$candidate)) {$failures[]='NETWORK_HOUR_WATCH_UNAVAILABLE';}
    $candidate='';
    if (!createPrivateFile($gateway['xHelpReport'],$candidate)) {$failures[]='XHELP_REPORT_WATCH_UNAVAILABLE';}
    if ($gateway['proxyId']===$gateway['bootstrapId']) {
        $candidate='';
        if (!createPrivateDirectory($gateway['xHelpDirectory'],$candidate)) {$failures[]='XHELP_DIRECTORY_UNAVAILABLE';}
    }
    $candidate='';
    if (!ensureNetworkMetricDefinition($candidate)) {$failures[]=$candidate===''?'NETWORK_METRIC_DEFINITION_UNAVAILABLE':$candidate;}
    foreach ($failures as $failure) {warnTelemetry($failure);}
    if (count($failures)>0) {$error=$failures[0];return false;}
    return true;
}

function readJsonFile($path,$missingValue,&$error) {
    if (!is_file($path)) {return $missingValue;}
    $raw=@file_get_contents($path);
    if ($raw===false) {
        $error='REGISTRY_UNAVAILABLE';
        return false;
    }
    $decoded=json_decode($raw,true);
    if (!is_array($decoded)) {
        $error='REGISTRY_CORRUPT';
        return false;
    }
    return $decoded;
}

function openStorageLock($path,$operation,&$error) {
    $handle=@fopen($path,'c+');
    if ($handle===false) {
        $error='REGISTRY_LOCK_UNAVAILABLE';
        return false;
    }
    @chmod($path,0600);
    if (!flock($handle,$operation)) {
        fclose($handle);
        $error='REGISTRY_LOCK_FAILED';
        return false;
    }
    return $handle;
}

function closeStorageLock($handle) {
    if (is_resource($handle)) {
        flock($handle,LOCK_UN);
        fclose($handle);
    }
}

function storageCoinPaths($coin) {
    global $gateway;

    $directory=$gateway['coinsDirectory'].'/'.$coin;
    return [
        'directory'=>$directory,
        'state'=>$directory.'/state.json',
        'lock'=>$directory.'/coin.lock',
        'rots'=>$directory.'/rots'
    ];
}

function ensureCoinLayout($coin,&$error) {
    $paths=storageCoinPaths($coin);
    if (!createPrivateDirectory($paths['directory'],$error) || !createPrivateDirectory($paths['rots'],$error)) {return false;}
    return createPrivateFile($paths['lock'],$error);
}

function coinAnchor($coin) {
    global $coinProtocols;

    if (!isset($coinProtocols[$coin]['anchorHeight'],$coinProtocols[$coin]['anchorHash'])) {return [];}
    return [(string)$coinProtocols[$coin]['anchorHeight']=>$coinProtocols[$coin]['anchorHash']];
}

function newCoinState($coin) {
    return [
        'version'=>2,
        'coin'=>$coin,
        'updatedAt'=>0,
        'leadingRotId'=>null,
        'checkpoints'=>coinAnchor($coin),
        'refreshedAt'=>0,
        'legacyHealth'=>[]
    ];
}

function coinStateFromRegistry(array $registry,$coin) {
    $coinState=isset($registry['coins'][$coin]) && is_array($registry['coins'][$coin])?$registry['coins'][$coin]:[];
    unset($coinState['version'],$coinState['coin'],$coinState['updatedAt'],$coinState['legacyHealth']);
    $legacy=[];
    $prefix=$coin.'|';
    foreach ($registry['legacyHealth'] as $key=>$value) {
        if (strpos($key,$prefix)===0 && is_array($value)) {$legacy[$key]=$value;}
    }
    return array_merge(newCoinState($coin),$coinState,['legacyHealth'=>$legacy]);
}

function registryFromCoinState($coin,array $state,array $records) {
    $coinState=$state;
    unset($coinState['version'],$coinState['coin'],$coinState['updatedAt'],$coinState['legacyHealth']);
    return [
        'version'=>2,
        'rots'=>$records,
        'coins'=>[$coin=>$coinState],
        'legacyHealth'=>isset($state['legacyHealth']) && is_array($state['legacyHealth'])?$state['legacyHealth']:[],
        'ipFailures'=>[]
    ];
}

function manifestValid($manifest) {
    return is_array($manifest) && isset($manifest['version']) && $manifest['version']===2;
}

function initializeStorageFiles(&$error) {
    global $gateway,$coinConfiguration;

    foreach (array_keys($coinConfiguration) as $coin) {
        if (!ensureCoinLayout($coin,$error)) {return false;}
        $paths=storageCoinPaths($coin);
        if (!is_file($paths['state'])) {
            $state=newCoinState($coin);
            $state['updatedAt']=time();
            if (!atomicWriteJson($paths['state'],$state,$error)) {return false;}
        }
    }
    if (!is_file($gateway['ipFailuresFile']) && !atomicWriteJson($gateway['ipFailuresFile'],['version'=>2,'updatedAt'=>time(),'failures'=>[]],$error)) {return false;}
    if (!createPrivateFile($gateway['proxyDirectoryLock'],$error) || !createPrivateFile($gateway['proxyDirectoryReport'],$error)) {return false;}
    if (!is_file($gateway['manifestFile']) && !atomicWriteJson($gateway['manifestFile'],['version'=>2],$error)) {return false;}
    if ($gateway['proxyId']===$gateway['bootstrapId']) {
        if (!is_file($gateway['proxyDirectoryFile']) && !atomicWriteJson($gateway['proxyDirectoryFile'],newProxyDirectory(),$error)) {return false;}
    }
    return true;
}

function initializeStorage(&$error) {
    global $gateway,$coinConfiguration;
    static $initialized=false;

    $error='';
    if ($initialized) {return true;}
    if (!validateRegistryConfiguration($error)) {return false;}
    if (!createPrivateDirectory($gateway['coinsDirectory'],$error) || !createPrivateFile($gateway['admissionLock'],$error)) {return false;}
    if (is_file($gateway['manifestFile'])) {
        $manifest=readJsonFile($gateway['manifestFile'],null,$error);
        if (!manifestValid($manifest)) {$error='REGISTRY_MANIFEST_CORRUPT';return false;}
        $complete=is_file($gateway['ipFailuresFile']) && is_file($gateway['proxyDirectoryLock']) && is_file($gateway['proxyDirectoryReport']);
        foreach (array_keys($coinConfiguration) as $coin) {
            $paths=storageCoinPaths($coin);
            if (!is_file($paths['state']) || !is_file($paths['lock']) || !is_dir($paths['rots'])) {$complete=false;break;}
        }
        if ($gateway['proxyId']===$gateway['bootstrapId'] && !is_file($gateway['proxyDirectoryFile'])) {$complete=false;}
        if ($complete) {
            $initialized=true;
            return true;
        }
    }
    $admission=openStorageLock($gateway['admissionLock'],LOCK_EX,$error);
    if ($admission===false) {return false;}
    if (is_file($gateway['manifestFile'])) {
        $manifest=readJsonFile($gateway['manifestFile'],null,$error);
        if (!manifestValid($manifest)) {
            $error='REGISTRY_MANIFEST_CORRUPT';
            closeStorageLock($admission);
            return false;
        }
    }
    $ok=initializeStorageFiles($error);
    closeStorageLock($admission);
    if ($ok) {$initialized=true;}
    return $ok;
}

function loadCoinRegistryUnlocked($coin,&$error) {
    $paths=storageCoinPaths($coin);
    $state=readJsonFile($paths['state'],newCoinState($coin),$error);
    if ($state===false || !isset($state['version'],$state['coin']) || $state['version']!==2 || $state['coin']!==$coin) {
        if ($state!==false) {$error='REGISTRY_COIN_STATE_CORRUPT';}
        return false;
    }
    if (!isset($state['checkpoints']) || !is_array($state['checkpoints'])) {$error='REGISTRY_COIN_STATE_CORRUPT';return false;}
    if (count($state['checkpoints'])===0) {$state['checkpoints']=coinAnchor($coin);}
    $records=[];
    $files=glob($paths['rots'].'/*.json');
    if (is_array($files)) {
        foreach ($files as $path) {
            $rotId=substr(basename($path),0,-5);
            $recordError='';
            $record=readJsonFile($path,null,$recordError);
            if (!preg_match('/^[0-9a-f]{32}$/',$rotId) || !validStoredRotRecord($record,$coin,$rotId)) {
                writeHealthEvent(['kind'=>'STORAGE_CORRUPT','coin'=>$coin,'rotId'=>preg_match('/^[0-9a-f]{32}$/',$rotId)?$rotId:null,'reason'=>'INVALID_ROT_RECORD']);
                continue;
            }
            $records[registryKey($coin,$rotId)]=$record;
        }
    }
    return registryFromCoinState($coin,$state,$records);
}

function sameStorageValue($left,$right) {
    $beforeChange=json_encode($left,JSON_UNESCAPED_SLASHES);
    $afterChange=json_encode($right,JSON_UNESCAPED_SLASHES);
    return $beforeChange!==false && $afterChange!==false && hash_equals($beforeChange,$afterChange);
}

function saveCoinRegistryUnlocked($coin,array $before,array $after,&$error) {
    $paths=storageCoinPaths($coin);
    $beforeRecords=isset($before['rots']) && is_array($before['rots'])?$before['rots']:[];
    $afterRecords=isset($after['rots']) && is_array($after['rots'])?$after['rots']:[];
    foreach ($afterRecords as $key=>$record) {
        if (!is_array($record) || !isset($record['rotId']) || !validStoredRotRecord($record,$coin,$record['rotId']) || $key!==registryKey($coin,$record['rotId'])) {$error='REGISTRY_INVALID_ROT_RECORD';return false;}
        if (!isset($beforeRecords[$key]) || !sameStorageValue($beforeRecords[$key],$record)) {
            if (!atomicWriteJson($paths['rots'].'/'.$record['rotId'].'.json',$record,$error)) {return false;}
        }
    }
    foreach ($beforeRecords as $key=>$record) {
        if (!isset($afterRecords[$key]) && is_array($record) && isset($record['rotId']) && safeRotId($record['rotId'])!==false) {
            $path=$paths['rots'].'/'.$record['rotId'].'.json';
            if (is_file($path) && !@unlink($path)) {$error='REGISTRY_WRITE_FAILED';return false;}
        }
    }
    $beforeState=coinStateFromRegistry($before,$coin);
    $afterState=coinStateFromRegistry($after,$coin);
    if (!is_file($paths['state']) || !sameStorageValue($beforeState,$afterState)) {
        $afterState['updatedAt']=time();
        if (!atomicWriteJson($paths['state'],$afterState,$error)) {return false;}
    }
    return true;
}

function routeableLeaderRecord($record,$coin,$now) {
    if (!is_array($record) || !isset($record['coin'],$record['status'],$record['readyUntil']) || $record['coin']!==$coin || !in_array($record['status'],['LEADING','READY'],true) || (int)$record['readyUntil']<$now) {return false;}
    return !isset($record['backoffUntil']) || (int)$record['backoffUntil']<=$now;
}

function reconstructCoinLeader(array &$registry,$coin,$now) {
    $current=isset($registry['coins'][$coin]['leadingRotId'])?$registry['coins'][$coin]['leadingRotId']:null;
    $valid=false;
    foreach ($registry['rots'] as $record) {
        if (is_array($record) && isset($record['rotId']) && $record['rotId']===$current && routeableLeaderRecord($record,$coin,$now)) {$valid=true;break;}
    }
    if ($valid) {return false;}
    $eligible=[];
    foreach ($registry['rots'] as $record) {if (routeableLeaderRecord($record,$coin,$now)) {$eligible[]=$record;}}
    usort($eligible,function($left,$right) {
        $leftLeading=isset($left['status']) && $left['status']==='LEADING'?0:1;
        $rightLeading=isset($right['status']) && $right['status']==='LEADING'?0:1;
        if ($leftLeading!==$rightLeading) {return $leftLeading<$rightLeading?-1:1;}
        $leftSeen=isset($left['lastSeenAt'])?(int)$left['lastSeenAt']:0;
        $rightSeen=isset($right['lastSeenAt'])?(int)$right['lastSeenAt']:0;
        if ($leftSeen!==$rightSeen) {return $leftSeen>$rightSeen?-1:1;}
        return strcmp($left['rotId'],$right['rotId']);
    });
    $replacement=count($eligible)>0?$eligible[0]['rotId']:null;
    if ($replacement===$current) {return false;}
    $registry['coins'][$coin]['leadingRotId']=$replacement;
    return true;
}

function readCoinRegistry($coin,$callback,&$error) {
    $error='';
    if (canonicalCoin($coin)===false || !initializeStorage($error)) {return false;}
    $paths=storageCoinPaths($coin);
    $lock=openStorageLock($paths['lock'],LOCK_SH,$error);
    if ($lock===false) {return false;}
    $registry=loadCoinRegistryUnlocked($coin,$error);
    if ($registry===false) {closeStorageLock($lock);return false;}
    expireRegistryRecords($registry,time(),false);
    $needsRepair=reconstructCoinLeader($registry,$coin,time());
    closeStorageLock($lock);
    if ($needsRepair) {
        $repairError='';
        changeCoinRegistry($coin,function(&$stored) use ($coin) {reconstructCoinLeader($stored,$coin,time());return true;},$repairError);
    }
    return call_user_func_array($callback,[&$registry]);
}

function changeCoinRegistry($coin,$callback,&$error) {
    $error='';
    if (canonicalCoin($coin)===false || !initializeStorage($error)) {return false;}
    $paths=storageCoinPaths($coin);
    $lock=openStorageLock($paths['lock'],LOCK_EX,$error);
    if ($lock===false) {return false;}
    $registry=loadCoinRegistryUnlocked($coin,$error);
    if ($registry===false) {closeStorageLock($lock);return false;}
    $before=$registry;
    expireRegistryRecords($registry,time(),true);
    reconstructCoinLeader($registry,$coin,time());
    $result=call_user_func_array($callback,[&$registry]);
    if (!sameStorageValue($before,$registry) && !saveCoinRegistryUnlocked($coin,$before,$registry,$error)) {$result=false;}
    closeStorageLock($lock);
    return $result;
}

function loadIpFailuresUnlocked(&$error) {
    global $gateway;

    $stored=readJsonFile($gateway['ipFailuresFile'],['version'=>2,'updatedAt'=>time(),'failures'=>[]],$error);
    if ($stored===false || !isset($stored['version'],$stored['failures']) || $stored['version']!==2 || !is_array($stored['failures'])) {
        if ($stored!==false) {$error='REGISTRY_IP_FAILURES_CORRUPT';}
        return false;
    }
    return $stored['failures'];
}

function saveIpFailuresUnlocked(array $failures,&$error) {
    global $gateway;
    return atomicWriteJson($gateway['ipFailuresFile'],['version'=>2,'updatedAt'=>time(),'failures'=>$failures],$error);
}

function changeIpFailures($callback,&$error) {
    global $gateway;

    $error='';
    if (!initializeStorage($error)) {return false;}
    $lock=openStorageLock($gateway['admissionLock'],LOCK_EX,$error);
    if ($lock===false) {return false;}
    $failures=loadIpFailuresUnlocked($error);
    if ($failures===false) {closeStorageLock($lock);return false;}
    $before=$failures;
    $now=time();
    foreach ($failures as $ip=>$failure) {
        if (!is_array($failure) || !isset($failure['lastFailureAt']) || $failure['lastFailureAt']+86400<$now) {unset($failures[$ip]);}
    }
    $result=call_user_func_array($callback,[&$failures]);
    if (!sameStorageValue($before,$failures) && !saveIpFailuresUnlocked($failures,$error)) {$result=false;}
    closeStorageLock($lock);
    return $result;
}

function changeAdmissionRegistry($coin,$callback,&$error) {
    global $gateway,$coinConfiguration;

    $error='';
    if (canonicalCoin($coin)===false || !initializeStorage($error)) {return false;}
    $admission=openStorageLock($gateway['admissionLock'],LOCK_EX,$error);
    if ($admission===false) {return false;}
    $paths=storageCoinPaths($coin);
    $coinLock=openStorageLock($paths['lock'],LOCK_EX,$error);
    if ($coinLock===false) {closeStorageLock($admission);return false;}
    $targetBefore=loadCoinRegistryUnlocked($coin,$error);
    if ($targetBefore===false) {closeStorageLock($coinLock);closeStorageLock($admission);return false;}
    $target=$targetBefore;
    expireRegistryRecords($target,time(),true);
    reconstructCoinLeader($target,$coin,time());
    $registry=['version'=>2,'rots'=>[],'coins'=>[],'legacyHealth'=>[],'ipFailures'=>[]];
    foreach (array_keys($coinConfiguration) as $otherCoin) {
        if ($otherCoin===$coin) {
            $part=$target;
        } else {
            $otherPaths=storageCoinPaths($otherCoin);
            $otherLock=openStorageLock($otherPaths['lock'],LOCK_SH,$error);
            if ($otherLock===false) {closeStorageLock($coinLock);closeStorageLock($admission);return false;}
            $part=loadCoinRegistryUnlocked($otherCoin,$error);
            closeStorageLock($otherLock);
            if ($part===false) {closeStorageLock($coinLock);closeStorageLock($admission);return false;}
        }
        $registry['rots']=array_merge($registry['rots'],$part['rots']);
        $registry['coins'][$otherCoin]=$part['coins'][$otherCoin];
        $registry['legacyHealth']=array_merge($registry['legacyHealth'],$part['legacyHealth']);
    }
    $failures=loadIpFailuresUnlocked($error);
    if ($failures===false) {closeStorageLock($coinLock);closeStorageLock($admission);return false;}
    $registry['ipFailures']=$failures;
    $beforeFailures=$failures;
    $result=call_user_func_array($callback,[&$registry]);
    $afterTarget=['version'=>2,'rots'=>[],'coins'=>[$coin=>isset($registry['coins'][$coin])?$registry['coins'][$coin]:[]],'legacyHealth'=>[],'ipFailures'=>[]];
    foreach ($registry['rots'] as $key=>$record) {if (is_array($record) && isset($record['coin']) && $record['coin']===$coin) {$afterTarget['rots'][$key]=$record;}}
    $prefix=$coin.'|';
    foreach ($registry['legacyHealth'] as $key=>$value) {if (strpos($key,$prefix)===0) {$afterTarget['legacyHealth'][$key]=$value;}}
    if (!sameStorageValue($targetBefore,$afterTarget) && !saveCoinRegistryUnlocked($coin,$targetBefore,$afterTarget,$error)) {$result=false;}
    if ($result!==false && !sameStorageValue($beforeFailures,$registry['ipFailures']) && !saveIpFailuresUnlocked($registry['ipFailures'],$error)) {$result=false;}
    closeStorageLock($coinLock);
    closeStorageLock($admission);
    return $result;
}

function expireRegistryRecords(array &$registry,$now,$recordEvents=false) {
    global $gateway;

    foreach ($registry['rots'] as $key=>&$record) {
        if (!is_array($record)) {
            unset($registry['rots'][$key]);
            continue;
        }
        if (isset($record['expiresAt']) && $record['expiresAt']<$now && (!isset($record['status']) || $record['status']!=='ENDED')) {
            $oldStatus=isset($record['status'])?$record['status']:'CANDIDATE';
            $record['status']='ENDED';
            $record['endedAt']=$now;
            $record['endedReason']='REGISTRATION_EXPIRED';
            if ($recordEvents) {
                queueRotMessage($record,'ROT_ENDED','Proxy ended the ROT registration: REGISTRATION_EXPIRED',$now);
                writeHealthEvent(['kind'=>'ROT_STATUS','coin'=>isset($record['coin'])?$record['coin']:null,'rotId'=>isset($record['rotId'])?$record['rotId']:null,'nickname'=>isset($record['nickname'])?$record['nickname']:null,'from'=>$oldStatus,'to'=>'ENDED','reason'=>'REGISTRATION_EXPIRED']);
            }
        }
        if (isset($record['endedAt']) && $record['endedAt']+$gateway['registrationRetention']<$now) {
            unset($registry['rots'][$key]);
        }
    }
    unset($record);
    foreach ($registry['ipFailures'] as $ip=>&$failure) {
        if (!is_array($failure) || !isset($failure['lastFailureAt']) || $failure['lastFailureAt']+86400<$now) {
            unset($registry['ipFailures'][$ip]);
        }
    }
    unset($failure);
}

function registryKey($coin,$rotId) {
    return $coin.'|'.$rotId;
}

function endpointKey($host,$port) {
    return $host.'|'.(int)$port;
}

function legacyRotMatch($coin,$host,$port) {
    global $coinConfiguration;

    if (!isset($coinConfiguration[$coin]['legacyRots'])) {return false;}
    foreach ($coinConfiguration[$coin]['legacyRots'] as $legacy) {
        if ($legacy['host']===$host && $legacy['port']===$port) {return $legacy;}
    }
    return false;
}

function requestSourceIp() {
    $value=isset($_SERVER['REMOTE_ADDR'])?$_SERVER['REMOTE_ADDR']:'';
    return is_string($value) && filter_var($value,FILTER_VALIDATE_IP)!==false?$value:false;
}

function isSecureRequest() {
    if (CC_PROXY_ALLOW_HTTP_REGISTRATION===true) {
        return true;
    }
    return isset($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='' && strtolower((string)$_SERVER['HTTPS'])!=='off';
}

function recordIpFailure($ip) {
    if ($ip===false) {return;}
    $error='';
    changeIpFailures(function(&$failuresMap) use ($ip) {
        $now=time();
        $current=isset($failuresMap[$ip]) && is_array($failuresMap[$ip])?$failuresMap[$ip]:[];
        $failures=isset($current['failures'])?(int)$current['failures']+1:1;
        $exponent=min(8,max(0,$failures-1));
        $seconds=min(86400,300*(2**$exponent));
        $failuresMap[$ip]=['failures'=>$failures,'lastFailureAt'=>$now,'until'=>$now+$seconds];
        if (count($failuresMap)>4096) {
            uasort($failuresMap,function($left,$right) {
                if ($left['lastFailureAt']===$right['lastFailureAt']) {return 0;}
                return $left['lastFailureAt']<$right['lastFailureAt']?-1:1;
            });
            while (count($failuresMap)>4096) {array_shift($failuresMap);}
        }
        return true;
    },$error);
}

function clearIpFailure(array &$registry,$ip) {
    if (isset($registry['ipFailures'][$ip])) {
        unset($registry['ipFailures'][$ip]);
    }
}

function ipCooldown(array $registry,$ip,$now) {
    if (!isset($registry['ipFailures'][$ip]) || !is_array($registry['ipFailures'][$ip])) {
        return 0;
    }
    $until=isset($registry['ipFailures'][$ip]['until'])?(int)$registry['ipFailures'][$ip]['until']:0;
    return max(0,$until-$now);
}

function safeRotId($value) {
    return is_string($value) && preg_match('/^[0-9a-f]{32}$/',$value)?$value:false;
}

function safeNickname($value) {
    return is_string($value) && preg_match('/^[A-Za-z0-9._-]{1,32}$/',$value)?$value:false;
}

function safeRotVersion($value) {
    return is_string($value) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]{0,31}$/',$value)?$value:false;
}

function validStoredRotRecord($record,$coin,$rotId) {
    $states=['CANDIDATE','READY','LEADING','RECOVERING','QUARANTINED','ENDED'];
    return is_array($record) &&
        isset($record['protocol'],$record['coin'],$record['rotId'],$record['nickname'],$record['host'],$record['port'],$record['authToken'],$record['registrationVersion'],$record['status']) &&
        $record['protocol']===1 && $record['coin']===$coin && $record['rotId']===$rotId && safeRotId($rotId)!==false && safeNickname($record['nickname'])!==false &&
        (!array_key_exists('rotVersion',$record) || safeRotVersion($record['rotVersion'])!==false) &&
        is_string($record['host']) && filter_var($record['host'],FILTER_VALIDATE_IP)!==false && is_int($record['port']) && $record['port']>=1 && $record['port']<=65535 &&
        is_string($record['authToken']) && preg_match('/^[0-9a-f]{64}$/',$record['authToken']) && is_string($record['registrationVersion']) && preg_match('/^[0-9a-f]{64}$/',$record['registrationVersion']) &&
        is_string($record['status']) && in_array($record['status'],$states,true);
}

function writeHealthEvent(array $event) {
    global $gateway;

    if ($gateway['networkHealth']===false) {return false;}
    $event=array_merge(['time'=>gmdate('c')],$event);
    unset($event['host'],$event['port'],$event['authToken']);
    $json=json_encode($event,JSON_UNESCAPED_SLASHES);
    return $json!==false && @file_put_contents($gateway['networkHealth'],$json."\n",FILE_APPEND|LOCK_EX)!==false;
}

function nextMessageSequence(array $record) {
    return isset($record['nextMessageSequence']) && is_int($record['nextMessageSequence']) && $record['nextMessageSequence']>0?$record['nextMessageSequence']:1;
}

function queueRotMessage(array &$record,$code,$text,$now=null) {
    if (!is_string($code) || !preg_match('/^[A-Z0-9_]{3,48}$/',$code)) {return false;}
    $text=substr(trim((string)$text),0,256);
    if ($text==='') {return false;}
    $now=is_int($now)?$now:time();
    if (!isset($record['messages']) || !is_array($record['messages'])) {$record['messages']=[];}
    if (count($record['messages'])>=32) {
        array_shift($record['messages']);
        $sequence=nextMessageSequence($record);
        $record['nextMessageSequence']=$sequence+1;
        $record['messages'][]=['sequence'=>$sequence,'time'=>$now,'code'=>'MESSAGE_OVERFLOW','text'=>'Earlier proxy messages were discarded by the bounded queue'];
        return true;
    }
    $sequence=nextMessageSequence($record);
    $record['nextMessageSequence']=$sequence+1;
    $record['messages'][]=['sequence'=>$sequence,'time'=>$now,'code'=>$code,'text'=>$text];
    return true;
}

function acknowledgeRotMessages(array &$record,$sequence) {
    if (!is_int($sequence) || $sequence<0) {return false;}
    $currentAck=isset($record['ackSequence'])?(int)$record['ackSequence']:0;
    if ($sequence<$currentAck) {$sequence=$currentAck;}
    $lastIssued=nextMessageSequence($record)-1;
    if ($sequence>$lastIssued) {return false;}
    if (!isset($record['messages']) || !is_array($record['messages'])) {$record['messages']=[];}
    $record['messages']=array_values(array_filter($record['messages'],function($message) use ($sequence) {
        return !is_array($message) || !isset($message['sequence']) || (int)$message['sequence']>$sequence;
    }));
    $record['ackSequence']=$sequence;
    return true;
}

function pendingRotMessages(array $record) {
    $messages=isset($record['messages']) && is_array($record['messages'])?array_slice(array_values($record['messages']),0,16):[];
    $result=[];
    foreach ($messages as $message) {
        if (!is_array($message) || !isset($message['sequence'],$message['time'],$message['code'],$message['text'])) {continue;}
        $item=[
            'sequence'=>(int)$message['sequence'],
            'time'=>(int)$message['time'],
            'code'=>substr((string)$message['code'],0,48),
            'text'=>substr((string)$message['text'],0,256)
        ];
        if (isset($message['count'])) {$item['count']=max(1,(int)$message['count']);}
        if (isset($message['lastTime'])) {$item['lastTime']=(int)$message['lastTime'];}
        $result[]=$item;
    }
    return $result;
}

function transitionMessage($from,$to,$reason) {
    if ($from===$to) {return false;}
    $code='ROT_'.$to;
    $text='Proxy changed ROT status from '.$from.' to '.$to;
    if (is_string($reason) && $reason!=='') {$text.=': '.$reason;}
    return ['code'=>$code,'text'=>$text];
}

function makeAuthToken() {
    try {
        return bin2hex(random_bytes(32));
    } catch (Exception $exception) {
        return false;
    }
}

function runRotRegisterOperation(array $input) {
    global $gateway,$networkEvent;

    $networkEvent['route']='rotRegister';
    if (!$gateway['acceptsRegistrations']) {
        sendJson(['ok'=>false,'error'=>'REGISTRATION_DISABLED'],503);
        return;
    }
    $sourceIp=requestSourceIp();
    $configurationError='';
    if (!validateRegistryConfiguration($configurationError)) {
        sendJson(['ok'=>false,'error'=>$configurationError],503);
        return;
    }
    if (!isSecureRequest()) {
        recordIpFailure($sourceIp);
        sendJson(['ok'=>false,'error'=>'HTTPS_REQUIRED'],426);
        return;
    }
    $coin=canonicalCoin(isset($input['coin'])?$input['coin']:null);
    $rotId=safeRotId(isset($input['rotId'])?$input['rotId']:null);
    $nickname=safeNickname(isset($input['nickname'])?$input['nickname']:null);
    $rotVersion=array_key_exists('rotVersion',$input)?safeRotVersion($input['rotVersion']):'';
    $port=isset($input['port'])?$input['port']:null;
    if ($coin===false || $rotId===false || $nickname===false || $rotVersion===false || !is_int($port) || $port<1 || $port>65535 || $sourceIp===false || !isset($input['protocol']) || $input['protocol']!==1) {
        recordIpFailure($sourceIp);
        sendJson(['ok'=>false,'error'=>'INVALID_REGISTRATION'],400);
        return;
    }
    $authToken=makeAuthToken();
    $registrationVersion=makeAuthToken();
    if ($authToken===false || $registrationVersion===false) {
        sendJson(['ok'=>false,'error'=>'AUTH_TOKEN_FAILED'],500);
        return;
    }
    $legacy=legacyRotMatch($coin,$sourceIp,$port);
    $error='';
    $result=changeAdmissionRegistry($coin,function(&$registry) use ($coin,$rotId,$nickname,$rotVersion,$port,$sourceIp,$authToken,$registrationVersion,$legacy,$gateway) {
        $now=time();
        $cooldown=ipCooldown($registry,$sourceIp,$now);
        if ($cooldown>0) {
            return ['cooldown'=>$cooldown];
        }
        $key=registryKey($coin,$rotId);
        $previous=isset($registry['rots'][$key]) && is_array($registry['rots'][$key])?$registry['rots'][$key]:[];
        if (isset($previous['status'],$previous['host']) && $previous['status']!=='ENDED' && $previous['host']!==$sourceIp) {
            return ['abuse'=>true,'reason'=>'ROT_ID_IP_CONFLICT'];
        }
        $activeTotal=0;
        $activeForIp=0;
        foreach ($registry['rots'] as $existingKey=>$existing) {
            if (!is_array($existing) || !isset($existing['status']) || $existing['status']==='ENDED' || isset($existing['expiresAt']) && (int)$existing['expiresAt']<$now) {continue;}
            $activeTotal++;
            if (isset($existing['host']) && $existing['host']===$sourceIp && $existingKey!==$key) {$activeForIp++;}
        }
        $isExisting=isset($registry['rots'][$key]);
        $withinPrimaryReserve=$gateway['primaryCoin']!==false && $gateway['primaryCoin']!=='' && $coin===$gateway['primaryCoin'] && $activeTotal<$gateway['maxActiveRegistrations']+$gateway['primaryReserve'];
        $withinGeneralCapacity=$activeTotal<$gateway['maxActiveRegistrations'];
        if (!$isExisting) {
            if (!$withinGeneralCapacity && !$withinPrimaryReserve) {
                return ['abuse'=>true,'reason'=>'CAPACITY_REACHED'];
            }
            if ($activeForIp>=$gateway['maxActiveRegistrationsPerIp']) {
                return ['abuse'=>true,'reason'=>'IP_LIMIT_REACHED'];
            }
        }
        $record=[
            'protocol'=>1,
            'coin'=>$coin,
            'rotId'=>$rotId,
            'nickname'=>$nickname,
            'host'=>$sourceIp,
            'port'=>$port,
            'authToken'=>$authToken,
            'registrationVersion'=>$registrationVersion,
            'trustedSeed'=>$legacy!==false,
            'observerPriority'=>$legacy!==false?$legacy['observerPriority']:1000,
            'status'=>'CANDIDATE',
            'registeredAt'=>$now,
            'lastSeenAt'=>$now,
            'lastStatusAt'=>0,
            'readyUntil'=>0,
            'expiresAt'=>$now+$gateway['registrationLifetime'],
            'statusLatencyMs'=>isset($previous['statusLatencyMs'])?$previous['statusLatencyMs']:null,
            'statusSamples'=>isset($previous['statusSamples'])?(int)$previous['statusSamples']:0,
            'checkpoints'=>isset($previous['checkpoints']) && is_array($previous['checkpoints'])?$previous['checkpoints']:[],
            'checkpointFailures'=>isset($previous['checkpointFailures'])?(int)$previous['checkpointFailures']:0,
            'retryAt'=>0,
            'backoffUntil'=>0,
            'consecutiveFailures'=>0,
            'messages'=>isset($previous['messages']) && is_array($previous['messages'])?$previous['messages']:[],
            'nextMessageSequence'=>isset($previous['nextMessageSequence'])?(int)$previous['nextMessageSequence']:1,
            'ackSequence'=>isset($previous['ackSequence'])?(int)$previous['ackSequence']:0
        ];
        if ($rotVersion!=='') {$record['rotVersion']=$rotVersion;}
        $registry['rots'][$key]=$record;
        clearIpFailure($registry,$sourceIp);
        return ['record'=>$registry['rots'][$key]];
    },$error);
    if ($result===false) {
        sendJson(['ok'=>false,'error'=>$error],503);
        return;
    }
    if (isset($result['cooldown'])) {
        sendJson(['ok'=>false,'error'=>'REGISTRATION_COOLDOWN','retryAfter'=>$result['cooldown']],429);
        return;
    }
    if (isset($result['abuse'])) {
        recordIpFailure($sourceIp);
        sendJson(['ok'=>false,'error'=>'REGISTRATION_LIMIT','reason'=>$result['reason']],429);
        return;
    }
    $record=$result['record'];
    $networkEvent['rotNickname']=$record['nickname'];
    $networkEvent['rotStatus']=$record['status'];
    $networkEvent['outcome']='CANDIDATE';
    sendJson([
        'ok'=>true,
        'protocol'=>1,
        'proxyId'=>$gateway['proxyId'],
        'rotId'=>$rotId,
        'nickname'=>$record['nickname'],
        'coin'=>$coin,
        'status'=>'CANDIDATE',
        'authToken'=>$authToken,
        'expiresIn'=>$gateway['registrationLifetime'],
        'timestampTolerance'=>$gateway['timestampTolerance']
    ],201);
}

function registrationRequestMac(array $record,$timestamp,$ackSequence) {
    global $gateway;

    $message='CCP1|REGISTRATION|'.$gateway['proxyId'].'|'.$record['rotId'].'|'.$record['coin'].'|'.$timestamp.'|'.$ackSequence;
    return hash_hmac('sha256',$message,$record['authToken']);
}

function registrationMessagesDigest(array $messages) {
    $json=json_encode(array_values($messages),JSON_UNESCAPED_SLASHES);
    return hash('sha256',$json===false?'[]':$json);
}

function signedRegistrationResponse(array $record,array $body) {
    global $gateway;

    $timestamp=time();
    $body['timestamp']=$timestamp;
    if (!isset($body['messages']) || !is_array($body['messages'])) {$body['messages']=[];}
    if (!isset($body['messageSequence']) || !is_int($body['messageSequence'])) {$body['messageSequence']=0;}
    $ok=!empty($body['ok'])?'1':'0';
    $error=isset($body['error'])?(string)$body['error']:'';
    $nickname=isset($body['nickname'])?(string)$body['nickname']:'';
    $latency=isset($body['statusLatencyMs']) && is_int($body['statusLatencyMs'])?(string)$body['statusLatencyMs']:'';
    $serverTime=isset($body['serverTime']) && is_int($body['serverTime'])?(string)$body['serverTime']:'';
    $message='CCP1|REGISTRATION-RES|'.$gateway['proxyId'].'|'.$record['rotId'].'|'.$record['coin'].'|'.$timestamp.'|'.$ok.'|'.$body['status'].'|'.$error.'|'.$nickname.'|'.$body['expiresIn'].'|'.$body['retryAfter'].'|'.$latency.'|'.$body['messageSequence'].'|'.registrationMessagesDigest($body['messages']).'|'.$serverTime;
    $body['mac']=hash_hmac('sha256',$message,$record['authToken']);
    return $body;
}

function getRegistryRecord($coin,$rotId,&$error) {
    $key=registryKey($coin,$rotId);
    return readCoinRegistry($coin,function(&$registry) use ($key) {
        return isset($registry['rots'][$key]) && is_array($registry['rots'][$key])?$registry['rots'][$key]:null;
    },$error);
}

function runRotRegistrationStatusOperation(array $input) {
    global $gateway,$networkEvent;

    $networkEvent['route']='rotRegistrationStatus';
    $sourceIp=requestSourceIp();
    $configurationError='';
    if (!validateRegistryConfiguration($configurationError)) {
        sendJson(['ok'=>false,'error'=>$configurationError],503);
        return;
    }
    $coin=canonicalCoin(isset($input['coin'])?$input['coin']:null);
    $rotId=safeRotId(isset($input['rotId'])?$input['rotId']:null);
    $timestamp=isset($input['timestamp'])?$input['timestamp']:null;
    $ackSequence=isset($input['ackSequence'])?$input['ackSequence']:null;
    $mac=isset($input['mac'])?$input['mac']:null;
    if ($coin===false || $rotId===false || !is_int($timestamp) || !is_int($ackSequence) || $ackSequence<0 || !is_string($mac) || !preg_match('/^[0-9a-f]{64}$/',$mac)) {
        recordIpFailure($sourceIp);
        sendJson(['ok'=>false,'error'=>'INVALID_REGISTRATION_AUTH'],401);
        return;
    }
    $error='';
    $record=getRegistryRecord($coin,$rotId,$error);
    if ($record===false) {
        sendJson(['ok'=>false,'error'=>$error],503);
        return;
    }
    if ($record===null) {
        $networkEvent['outcome']='REGISTRATION_NOT_FOUND';
        sendJson(['ok'=>false,'error'=>'REGISTRATION_NOT_FOUND'],404);
        return;
    }
    if (!isset($record['authToken'],$record['host']) || $sourceIp===false || !hash_equals($record['host'],$sourceIp) || !hash_equals(registrationRequestMac($record,$timestamp,$ackSequence),$mac)) {
        recordIpFailure($sourceIp);
        sendJson(['ok'=>false,'error'=>'INVALID_REGISTRATION_AUTH'],401);
        return;
    }
    if ($ackSequence>nextMessageSequence($record)-1) {
        recordIpFailure($sourceIp);
        sendJson(['ok'=>false,'error'=>'INVALID_MESSAGE_ACK'],400);
        return;
    }
    $now=time();
    if (abs($now-$timestamp)>$gateway['timestampTolerance']) {
        $body=[
            'ok'=>false,
            'protocol'=>1,
            'proxyId'=>$gateway['proxyId'],
            'rotId'=>$record['rotId'],
            'coin'=>$record['coin'],
            'status'=>$record['status'],
            'error'=>'CLOCK_SKEW',
            'serverTime'=>$now,
            'expiresIn'=>$record['status']==='ENDED'?0:max(0,$record['expiresAt']-$now),
            'retryAfter'=>0,
            'messageSequence'=>$ackSequence,
            'messages'=>[]
        ];
        $networkEvent['outcome']='CLOCK_SKEW';
        sendJson(signedRegistrationResponse($record,$body),409);
        return;
    }
    $retryDue=!isset($record['retryAt']) || $record['retryAt']<=$now;
    $shouldProbe=(in_array($record['status'],['CANDIDATE','RECOVERING','QUARANTINED'],true) && $retryDue) || (in_array($record['status'],['LEADING','READY'],true) && isset($record['lastStatusAt']) && $record['lastStatusAt']+300<=$now);
    if ($record['status']!=='ENDED' && $shouldProbe) {
        $record=probeRegisteredRot($record);
    }
    $error='';
    $updated=changeCoinRegistry($record['coin'],function(&$registry) use ($record,$now,$gateway,$ackSequence) {
        $key=registryKey($record['coin'],$record['rotId']);
        if (!isset($registry['rots'][$key]) || !is_array($registry['rots'][$key])) {return ['missing'=>true];}
        $current=&$registry['rots'][$key];
        if (!isset($current['registrationVersion'],$record['registrationVersion']) || !hash_equals($current['registrationVersion'],$record['registrationVersion'])) {return ['changed'=>true];}
        if (!acknowledgeRotMessages($current,$ackSequence)) {return ['invalidAck'=>true];}
        $evaluated=$record;
        if (isset($evaluated['_trustResponse']) && is_array($evaluated['_trustResponse'])) {
            $trustResponse=$evaluated['_trustResponse'];
            unset($evaluated['_trustResponse']);
            $evaluated=completeProbeTrust($registry,$evaluated,$trustResponse);
        }
        $oldStatus=isset($current['status'])?$current['status']:'CANDIDATE';
        $probeFields=['status','statusReason','lastStatusAt','readyUntil','retryAt','statusLatencyMs','statusSamples','lastHeight','lastBlockHash','heightReference','checkpoints','checkpointFailures','consecutiveFailures','backoffUntil','endedAt','endedReason'];
        foreach ($probeFields as $field) {
            if (array_key_exists($field,$evaluated)) {$current[$field]=$evaluated[$field];}
        }
        $current['lastSeenAt']=$now;
        if ($current['status']!=='ENDED') {$current['expiresAt']=$now+$gateway['registrationLifetime'];}
        $newStatus=isset($current['status'])?$current['status']:$oldStatus;
        $reason=isset($current['statusReason']) && $current['statusReason']!==''?$current['statusReason']:(isset($current['endedReason'])?$current['endedReason']:'');
        $message=transitionMessage($oldStatus,$newStatus,$reason);
        if ($message!==false) {queueRotMessage($current,$message['code'],$message['text'],$now);}
        return ['record'=>$current,'transition'=>$message===false?null:['from'=>$oldStatus,'to'=>$newStatus,'reason'=>$reason]];
    },$error);
    if ($updated===false) {
        sendJson(['ok'=>false,'error'=>$error],503);
        return;
    }
    if (isset($updated['changed'])) {
        sendJson(['ok'=>false,'error'=>'REGISTRATION_CHANGED'],409);
        return;
    }
    if (isset($updated['invalidAck'])) {
        sendJson(['ok'=>false,'error'=>'INVALID_MESSAGE_ACK'],400);
        return;
    }
    if (isset($updated['missing']) || !isset($updated['record']) || !is_array($updated['record'])) {
        sendJson(['ok'=>false,'error'=>'REGISTRATION_NOT_FOUND'],404);
        return;
    }
    $transition=isset($updated['transition'])?$updated['transition']:null;
    $updated=$updated['record'];
    if (is_array($transition)) {
        writeHealthEvent(['kind'=>'ROT_STATUS','coin'=>$updated['coin'],'rotId'=>$updated['rotId'],'nickname'=>$updated['nickname'],'from'=>$transition['from'],'to'=>$transition['to'],'reason'=>$transition['reason']]);
    }
    $messages=pendingRotMessages($updated);
    $messageSequence=count($messages)>0?(int)$messages[count($messages)-1]['sequence']:$ackSequence;
    $body=[
        'ok'=>true,
        'protocol'=>1,
        'proxyId'=>$gateway['proxyId'],
        'rotId'=>$updated['rotId'],
        'nickname'=>$updated['nickname'],
        'coin'=>$updated['coin'],
        'status'=>$updated['status'],
        'expiresIn'=>$updated['status']==='ENDED'?0:max(0,$updated['expiresAt']-$now),
        'retryAfter'=>isset($updated['retryAt'])?max(0,$updated['retryAt']-$now):0,
        'statusLatencyMs'=>isset($updated['statusLatencyMs'])?$updated['statusLatencyMs']:null,
        'messageSequence'=>$messageSequence,
        'messages'=>$messages
    ];
    $networkEvent['rotNickname']=$updated['nickname'];
    $networkEvent['rotStatus']=$updated['status'];
    $networkEvent['statusLatencyMs']=isset($updated['statusLatencyMs'])?$updated['statusLatencyMs']:null;
    $networkEvent['outcome']=$updated['status'];
    sendJson(signedRegistrationResponse($updated,$body),200);
}

function registeredRotsForCoin($coin) {
    global $gateway;

    $error='';
    $records=readCoinRegistry($coin,function(&$registry) use ($coin,$gateway) {
        $result=[];
        $now=time();
        foreach ($registry['rots'] as $record) {
            $fresh=isset($record['readyUntil'])?$record['readyUntil']>=$now:(isset($record['lastStatusAt']) && $record['lastStatusAt']+$gateway['statusFreshness']>=$now);
            $available=!isset($record['backoffUntil']) || $record['backoffUntil']<=$now;
            if (is_array($record) && isset($record['coin'],$record['status']) && $record['coin']===$coin && in_array($record['status'],['LEADING','READY'],true) && $fresh && $available) {
                $result[]=$record;
            }
        }
        return $result;
    },$error);
    return is_array($records)?$records:[];
}

function legacyHealthForCoin($coin) {
    $error='';
    $health=readCoinRegistry($coin,function(&$registry) use ($coin) {
        $prefix=$coin.'|';
        $result=[];
        foreach ($registry['legacyHealth'] as $key=>$value) {
            if (strpos($key,$prefix)===0 && is_array($value)) {$result[$key]=$value;}
        }
        return $result;
    },$error);
    return is_array($health)?$health:[];
}

function rotsForCoin($coin) {
    global $coinConfiguration;

    $registered=registeredRotsForCoin($coin);
    $registeredByEndpoint=[];
    $additional=[];
    $deferred=[];
    $legacyHealth=legacyHealthForCoin($coin);
    $now=time();
    foreach ($registered as $rot) {$registeredByEndpoint[endpointKey($rot['host'],$rot['port'])]=$rot;}
    $rots=[];
    foreach ($coinConfiguration[$coin]['legacyRots'] as $rot) {
        $key=endpointKey($rot['host'],$rot['port']);
        if (isset($registeredByEndpoint[$key])) {
            $replacement=$registeredByEndpoint[$key];
            $replacement['observerPriority']=$rot['observerPriority'];
            $rots[]=$replacement;
            unset($registeredByEndpoint[$key]);
        } else {
            $rot['coin']=$coin;
            $healthKey=$coin.'|'.$key;
            if (isset($legacyHealth[$healthKey]['backoffUntil']) && $legacyHealth[$healthKey]['backoffUntil']>$now) {
                $rot['backoffUntil']=$legacyHealth[$healthKey]['backoffUntil'];
                $rot['consecutiveFailures']=isset($legacyHealth[$healthKey]['consecutiveFailures'])?(int)$legacyHealth[$healthKey]['consecutiveFailures']:0;
                $deferred[]=$rot;
            } else {
                if (isset($legacyHealth[$healthKey]['consecutiveFailures'])) {$rot['consecutiveFailures']=(int)$legacyHealth[$healthKey]['consecutiveFailures'];}
                $rots[]=$rot;
            }
        }
    }
    foreach ($registeredByEndpoint as $rot) {$additional[]=$rot;}
    usort($additional,function($left,$right) {
        $leftTime=isset($left['registeredAt'])?(int)$left['registeredAt']:0;
        $rightTime=isset($right['registeredAt'])?(int)$right['registeredAt']:0;
        if ($leftTime===$rightTime) {return strcmp($left['rotId'],$right['rotId']);}
        return $leftTime<$rightTime?-1:1;
    });
    foreach ($additional as $rot) {$rots[]=$rot;}
    if (count($rots)===0 && count($deferred)>0) {
        usort($deferred,function($left,$right) {return $left['backoffUntil']<$right['backoffUntil']?-1:1;});
        $rots[]=$deferred[0];
    }
    return $rots;
}

function configureCoin($coin) {
    global $coinConfiguration,$gateway,$rots;

    if (!isset($coinConfiguration[$coin])) {return false;}
    $gateway['coin']=$coin;
    $gateway['versionByte']=$coinConfiguration[$coin]['versionByte'];
    $gateway['bech32Hrp']=$coinConfiguration[$coin]['bech32Hrp'];
    $rots=rotsForCoin($coin);
    return true;
}

function routeableRotCount($coin) {
    global $coinConfiguration;

    if (!isset($coinConfiguration[$coin])) {return 0;}
    $registered=registeredRotsForCoin($coin);
    $endpoints=[];
    foreach ($registered as $rot) {
        if (isset($rot['host'],$rot['port'])) {$endpoints[endpointKey($rot['host'],$rot['port'])]=true;}
    }
    $health=legacyHealthForCoin($coin);
    $now=time();
    foreach ($coinConfiguration[$coin]['legacyRots'] as $rot) {
        $endpoint=endpointKey($rot['host'],$rot['port']);
        if (isset($endpoints[$endpoint])) {continue;}
        $key=$coin.'|'.$endpoint;
        if (isset($health[$key]['backoffUntil']) && (int)$health[$key]['backoffUntil']>$now) {continue;}
        $endpoints[$endpoint]=true;
    }
    return count($endpoints);
}

function registeredRotCount($coin) {
    $error='';
    $count=readCoinRegistry($coin,function(&$registry) {
        $count=0;
        foreach ($registry['rots'] as $record) {
            if (is_array($record) && isset($record['status']) && $record['status']!=='ENDED') {$count++;}
        }
        return $count;
    },$error);
    return is_int($count)?$count:0;
}

function directoryRotCounts() {
    global $coinConfiguration;

    $counts=[];
    foreach (array_keys($coinConfiguration) as $coin) {$counts[$coin]=routeableRotCount($coin);}
    return $counts;
}

function publicProxyInfo() {
    global $gateway,$coinConfiguration;

    if ($gateway['proxyId']===false || $gateway['publicUrl']===false) {return false;}
    $counts=[];
    $registered=[];
    foreach (array_keys($coinConfiguration) as $coin) {
        $counts[$coin]=routeableRotCount($coin);
        $registered[$coin]=registeredRotCount($coin);
    }
    return [
        'sourceId'=>CC_PROXY_SOURCE_ID,
        'proxyId'=>$gateway['proxyId'],
        'proxyUrl'=>$gateway['publicUrl'],
        'walletOrigin'=>$gateway['origin'],
        'acceptsRegistrations'=>$gateway['acceptsRegistrations'],
        'acceptedCoins'=>array_values(array_keys($coinConfiguration)),
        'registeredRots'=>$registered,
        'routeableRots'=>$counts,
        'observedAt'=>time()
    ];
}

function normalizeDirectoryProxyUrl($value) {
    if (!is_string($value) || strlen($value)>512) {return false;}
    $parts=@parse_url(trim($value));
    if (!is_array($parts) || !isset($parts['scheme'],$parts['host'],$parts['path']) || strtolower($parts['scheme'])!=='https' || $parts['path']!=='/proxy.php') {return false;}
    if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || isset($parts['port']) && (int)$parts['port']!==443) {return false;}
    $host=strtolower($parts['host']);
    if (strlen($host)>64 || !preg_match('/^(?=.{3,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/',$host)) {return false;}
    return 'https://'.$host.'/proxy.php';
}

function normalizeDirectoryCounts($value,$allowEmpty=false) {
    if (!is_array($value) || count($value)>100 || (!$allowEmpty && count($value)<1)) {return false;}
    $counts=[];
    foreach ($value as $coin=>$count) {
        $coin=is_string($coin)?strtoupper(trim($coin)):'';
        if (!preg_match('/^[A-Z0-9]{2,10}$/',$coin) || !is_int($count) || $count<0 || $count>10000) {return false;}
        $counts[$coin]=$count;
    }
    ksort($counts,SORT_STRING);
    return $counts;
}

function emptyLocalCoinCounts() {
    global $coinConfiguration;

    $counts=[];
    foreach (array_keys($coinConfiguration) as $coin) {$counts[$coin]=0;}
    return $counts;
}

function newProxyDirectory() {
    global $gateway;

    $proxies=[];
    if ($gateway['publicUrl']!==false) {$proxies[$gateway['publicUrl']]=['status'=>'OK','registeredRots'=>emptyLocalCoinCounts()];}
    return ['schemaVersion'=>2,'bootstrapId'=>$gateway['bootstrapId'],'proxies'=>$proxies];
}

function directoryCountsDigest(array $counts) {
    ksort($counts,SORT_STRING);
    $json=json_encode($counts,JSON_UNESCAPED_SLASHES);
    return $json===false?false:hash('sha256',$json);
}

function noteDirectoryReportSuccess(array $counts) {
    global $directoryReportSuccessDigest;

    $digest=directoryCountsDigest($counts);
    if ($digest!==false) {$directoryReportSuccessDigest=$digest;}
}

function writeCachedProxyDirectory(array $directory,&$error) {
    global $gateway;

    $lock=openStorageLock($gateway['proxyDirectoryLock'],LOCK_EX,$error);
    if ($lock===false) {return false;}
    try {
        return atomicWriteJson($gateway['proxyDirectoryFile'],$directory,$error);
    } finally {
        closeStorageLock($lock);
    }
}

function normalizedProxyDirectory($value,&$migrated) {
    global $gateway;

    $migrated=false;
    if (!is_array($value) || !isset($value['bootstrapId'],$value['proxies']) || $value['bootstrapId']!==$gateway['bootstrapId'] || !is_array($value['proxies'])) {return false;}
    $schema=isset($value['schemaVersion'])?$value['schemaVersion']:1;
    if ($schema!==1 && $schema!==2) {return false;}
    $items=[];
    $okCount=0;
    $pendingCount=0;
    foreach ($value['proxies'] as $inputUrl=>$inputEntry) {
        $url=normalizeDirectoryProxyUrl($inputUrl);
        if ($schema===1) {
            if (is_array($inputEntry) && isset($inputEntry['status'])) {
                $status=is_string($inputEntry['status'])?strtoupper(trim($inputEntry['status'])):'';
                if (isset($inputEntry['registeredRots'])) {
                    $counts=normalizeDirectoryCounts($inputEntry['registeredRots'],$status!=='OK');
                } else {
                    $transitionalCounts=$inputEntry;
                    unset($transitionalCounts['status']);
                    $counts=normalizeDirectoryCounts($transitionalCounts,$status!=='OK');
                }
            } else {
                $status='OK';
                $counts=normalizeDirectoryCounts($inputEntry);
            }
            $migrated=true;
        } else {
            if (!is_array($inputEntry) || !isset($inputEntry['status'],$inputEntry['registeredRots']) || !is_string($inputEntry['status'])) {return false;}
            $status=strtoupper(trim($inputEntry['status']));
            $counts=normalizeDirectoryCounts($inputEntry['registeredRots'],$status!=='OK');
        }
        if ($url===false || $counts===false || isset($items[$url]) || !in_array($status,['OK','PROSPECT','CANDIDATE'],true)) {return false;}
        if ($status==='OK') {$okCount++;} else {$pendingCount++;}
        $items[$url]=['status'=>$status,'registeredRots'=>$counts];
    }
    if ($okCount>$gateway['directoryMax'] || $pendingCount>$gateway['directoryPendingMax']) {return false;}
    ksort($items,SORT_STRING);
    return ['schemaVersion'=>2,'bootstrapId'=>$gateway['bootstrapId'],'proxies'=>$items];
}

function importLegacyProxyCandidates(array $directory,&$changed) {
    global $gateway;

    $path=$gateway['legacyProxyCandidatesFile'];
    if ($gateway['proxyId']!==$gateway['bootstrapId'] || !is_string($path) || !is_file($path)) {return $directory;}
    $error='';
    $legacy=readJsonFile($path,null,$error);
    if (!is_array($legacy) || !isset($legacy['bootstrapId'],$legacy['candidates']) || $legacy['bootstrapId']!==$gateway['bootstrapId'] || !is_array($legacy['candidates'])) {return $directory;}
    foreach ($legacy['candidates'] as $inputUrl=>$inputCounts) {
        if (count($directory['proxies'])>=$gateway['directoryMax']+$gateway['directoryPendingMax']) {break;}
        $url=normalizeDirectoryProxyUrl($inputUrl);
        $counts=normalizeDirectoryCounts($inputCounts);
        if ($url===false || $counts===false || isset($directory['proxies'][$url])) {continue;}
        $directory['proxies'][$url]=['status'=>'CANDIDATE','registeredRots'=>$counts];
        $changed=true;
    }
    ksort($directory['proxies'],SORT_STRING);
    return $directory;
}

function readProxyDirectory($path,$missing,&$error) {
    $value=readJsonFile($path,$missing,$error);
    if ($value===false) {return false;}
    $migrated=false;
    $directory=normalizedProxyDirectory($value,$migrated);
    if ($directory===false) {$error='PROXY_DIRECTORY_CORRUPT';return false;}
    if ($migrated && !atomicWriteJson($path,$directory,$error)) {return false;}
    return $directory;
}

function proxyIdFromDirectoryUrl($url) {
    $parts=parse_url($url);
    $host=is_array($parts) && isset($parts['host'])?strtolower($parts['host']):false;
    return is_string($host) && preg_match('/^[A-Za-z0-9._-]{3,64}$/',$host)?$host:false;
}

function proxyDirectoryEnvelope(array $directory) {
    global $gateway;

    $proxies=[];
    foreach ($directory['proxies'] as $url=>$entry) {
        if ($entry['status']!=='OK') {continue;}
        $counts=$entry['registeredRots'];
        $proxyId=proxyIdFromDirectoryUrl($url);
        if ($proxyId===false) {continue;}
        $proxies[]=[
            'proxyId'=>$proxyId,
            'proxyUrl'=>$url,
            'acceptsRegistrations'=>true,
            'acceptedCoins'=>array_keys($counts),
            'registeredRots'=>$counts
        ];
    }
    $now=time();
    return ['ok'=>true,'protocol'=>1,'generatedAt'=>$now,'expiresAt'=>$now+86400,'bootstrap'=>$gateway['bootstrapId'],'primaryCoin'=>$gateway['primaryCoin'],'proxies'=>$proxies];
}

function simpleDirectoryFromEnvelope($value) {
    global $gateway;

    if (!is_array($value) || !isset($value['ok'],$value['protocol'],$value['bootstrap'],$value['proxies']) || $value['ok']!==true || $value['protocol']!==1 || $value['bootstrap']!==$gateway['bootstrapId'] || !is_array($value['proxies']) || count($value['proxies'])<1 || count($value['proxies'])>$gateway['directoryMax']) {return false;}
    $proxies=[];
    foreach ($value['proxies'] as $proxy) {
        if (!is_array($proxy) || !isset($proxy['proxyUrl'],$proxy['acceptedCoins'],$proxy['registeredRots']) || !is_array($proxy['acceptedCoins'])) {return false;}
        $url=normalizeDirectoryProxyUrl($proxy['proxyUrl']);
        $counts=normalizeDirectoryCounts($proxy['registeredRots']);
        $accepted=[];
        foreach ($proxy['acceptedCoins'] as $coin) {
            if (!is_string($coin) || !preg_match('/^[A-Z0-9]{2,10}$/',$coin) || isset($accepted[$coin])) {return false;}
            $accepted[$coin]=true;
        }
        ksort($accepted,SORT_STRING);
        if ($url===false || $counts===false || array_keys($counts)!==array_keys($accepted) || isset($proxies[$url])) {return false;}
        $proxies[$url]=['status'=>'OK','registeredRots'=>$counts];
    }
    ksort($proxies,SORT_STRING);
    return ['schemaVersion'=>2,'bootstrapId'=>$gateway['bootstrapId'],'proxies'=>$proxies];
}

function postJsonDocument($url,array $body,&$error,$timeout=5,&$traffic=null) {
    $error='';
    $traffic=['requestBytes'=>0,'responseBytes'=>0];
    $raw=json_encode($body,JSON_UNESCAPED_SLASHES);
    if ($raw===false) {$error='BOOTSTRAP_REQUEST_FAILED';return false;}
    $traffic['requestBytes']=strlen($raw);
    $context=stream_context_create([
        'http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\nConnection: close\r\n",'content'=>$raw,'timeout'=>$timeout,'ignore_errors'=>true,'follow_location'=>0],
        'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]
    ]);
    $response=@file_get_contents($url,false,$context,0,262145);
    $traffic['responseBytes']=is_string($response)?strlen($response):0;
    if ($response===false || strlen($response)>262144) {$error='BOOTSTRAP_UNAVAILABLE';return false;}
    $decoded=json_decode($response,true);
    if (!is_array($decoded)) {$error='BOOTSTRAP_INVALID_RESPONSE';return false;}
    return $decoded;
}

function verifiedCandidateCounts($url,&$error) {
    $proxyId=proxyIdFromDirectoryUrl($url);
    $info=postJsonDocument($url,['operation'=>'proxyInfo','protocol'=>1],$error,3);
    if ($info===false) {$error='CANDIDATE_PROXY_INFO_UNAVAILABLE';return false;}
    $infoId=isset($info['proxyId']) && is_string($info['proxyId'])?strtolower($info['proxyId']):'';
    $infoUrl=isset($info['proxyUrl'])?normalizeDirectoryProxyUrl($info['proxyUrl']):false;
    if (!isset($info['ok'],$info['protocol']) || $info['ok']!==true || $info['protocol']!==1 || $proxyId===false || !hash_equals($proxyId,$infoId) || $infoUrl===false || !hash_equals($url,$infoUrl)) {$error='CANDIDATE_PROXY_INFO_INVALID';return false;}
    if (!isset($info['acceptedCoins'],$info['routeableRots']) || !configurationList($info['acceptedCoins'])) {$error='CANDIDATE_PROXY_INFO_INVALID';return false;}
    $accepted=[];
    foreach ($info['acceptedCoins'] as $coin) {
        $coin=configurationTicker($coin);
        if ($coin===false || isset($accepted[$coin])) {$error='CANDIDATE_PROXY_INFO_INVALID';return false;}
        $accepted[$coin]=true;
    }
    ksort($accepted,SORT_STRING);
    $counts=normalizeDirectoryCounts($info['routeableRots']);
    if ($counts===false || array_keys($counts)!==array_keys($accepted)) {$error='CANDIDATE_PROXY_INFO_INVALID';return false;}
    return $counts;
}

function updateBootstrapDirectory(array $input,&$error) {
    global $gateway;

    $error='';
    $url=isset($input['proxyUrl'])?normalizeDirectoryProxyUrl($input['proxyUrl']):false;
    $counts=isset($input['registeredRots'])?normalizeDirectoryCounts($input['registeredRots']):false;
    if ($url===false || $counts===false) {$error='INVALID_PROXY_HELLO';return false;}

    /* Approved proxies retain the original direct update path. */
    $lock=openStorageLock($gateway['proxyDirectoryLock'],LOCK_EX,$error);
    if ($lock===false) {return false;}
    try {
        $directory=readProxyDirectory($gateway['proxyDirectoryFile'],newProxyDirectory(),$error);
        if ($directory===false) {return false;}
        $ownCounts=directoryRotCounts();
        $directory['proxies'][$gateway['publicUrl']]=['status'=>'OK','registeredRots'=>$ownCounts];
        $status=isset($directory['proxies'][$url])?$directory['proxies'][$url]['status']:'UNKNOWN';
        if ($status==='OK') {
            $directory['proxies'][$url]['registeredRots']=$counts;
            ksort($directory['proxies'],SORT_STRING);
            if (!atomicWriteJson($gateway['proxyDirectoryFile'],$directory,$error)) {return false;}
            noteDirectoryReportSuccess($ownCounts);
            return $directory;
        }
    } finally {
        closeStorageLock($lock);
    }

    $verifiedCounts=verifiedCandidateCounts($url,$error);
    if ($verifiedCounts===false) {return false;}

    $lock=openStorageLock($gateway['proxyDirectoryLock'],LOCK_EX,$error);
    if ($lock===false) {return false;}
    try {
        $directory=readProxyDirectory($gateway['proxyDirectoryFile'],newProxyDirectory(),$error);
        if ($directory===false) {return false;}
        $ownCounts=directoryRotCounts();
        $directory['proxies'][$gateway['publicUrl']]=['status'=>'OK','registeredRots'=>$ownCounts];
        $status=isset($directory['proxies'][$url])?$directory['proxies'][$url]['status']:'UNKNOWN';
        if ($status==='PROSPECT') {
            $okCount=0;
            foreach ($directory['proxies'] as $entry) {if ($entry['status']==='OK') {$okCount++;}}
            if ($okCount>=$gateway['directoryMax']) {$error='PROXY_DIRECTORY_FULL';return false;}
            $directory['proxies'][$url]=['status'=>'OK','registeredRots'=>$verifiedCounts];
        } elseif ($status==='OK' || $status==='CANDIDATE') {
            $directory['proxies'][$url]['registeredRots']=$verifiedCounts;
        } else {
            $pendingCount=0;
            foreach ($directory['proxies'] as $entry) {if ($entry['status']!=='OK') {$pendingCount++;}}
            if ($pendingCount>=$gateway['directoryPendingMax']) {$error='PROXY_DIRECTORY_PENDING_FULL';return false;}
            $directory['proxies'][$url]=['status'=>'CANDIDATE','registeredRots'=>$verifiedCounts];
        }
        ksort($directory['proxies'],SORT_STRING);
        if (!atomicWriteJson($gateway['proxyDirectoryFile'],$directory,$error)) {return false;}
        noteDirectoryReportSuccess($ownCounts);
        return $directory;
    } finally {
        closeStorageLock($lock);
    }
}

function refreshBootstrapSelf(&$error) {
    global $gateway;

    $lock=openStorageLock($gateway['proxyDirectoryLock'],LOCK_EX,$error);
    if ($lock===false) {return false;}
    try {
        $directory=readProxyDirectory($gateway['proxyDirectoryFile'],newProxyDirectory(),$error);
        if ($directory===false) {return false;}
        $counts=directoryRotCounts();
        $directory['proxies'][$gateway['publicUrl']]=['status'=>'OK','registeredRots'=>$counts];
        if (!atomicWriteJson($gateway['proxyDirectoryFile'],$directory,$error)) {return false;}
        noteDirectoryReportSuccess($counts);
        return $directory;
    } finally {
        closeStorageLock($lock);
    }
}

function requestBootstrapDirectory(&$error,$timeout=5,$counts=null) {
    global $gateway;

    if ($gateway['bootstrapId']===false || $gateway['bootstrapUrl']===false || $gateway['publicUrl']===false) {$error='BOOTSTRAP_NOT_CONFIGURED';return false;}
    if ($counts===null) {$counts=directoryRotCounts();}
    $counts=normalizeDirectoryCounts($counts);
    if ($counts===false) {$error='INVALID_PROXY_COVERAGE';return false;}
    $traffic=[];
    $response=postJsonDocument($gateway['bootstrapUrl'],[
        'operation'=>'proxyHello',
        'protocol'=>1,
        'bootstrapId'=>$gateway['bootstrapId'],
        'proxyUrl'=>$gateway['publicUrl'],
        'registeredRots'=>$counts
    ],$error,$timeout,$traffic);
    recordCentralTraffic($traffic,is_array($response) && isset($response['ok']) && $response['ok']===true);
    if ($response===false) {return false;}
    $directory=simpleDirectoryFromEnvelope($response);
    if ($directory===false) {$error='BOOTSTRAP_INVALID_DIRECTORY';return false;}
    if (!writeCachedProxyDirectory($directory,$error)) {return false;}
    noteDirectoryReportSuccess($counts);
    return $directory;
}

function runProxyPingOperation(array $input) {
    global $gateway,$networkEvent;

    $networkEvent['route']='proxyPing';
    $nonce=isset($input['nonce'])?$input['nonce']:null;
    if (!isset($input['protocol']) || $input['protocol']!==1 || !is_string($nonce) || !preg_match('/^[0-9a-f]{32}$/',$nonce) || $gateway['proxyId']===false) {
        sendJson(['ok'=>false,'error'=>'INVALID_PROXY_PING'],400);
        return;
    }
    $networkEvent['outcome']='OK';
    sendJson(['ok'=>true,'protocol'=>1,'proxyId'=>$gateway['proxyId'],'nonce'=>$nonce]);
}

function runProxyInfoOperation() {
    global $networkEvent;

    $networkEvent['route']='proxyInfo';
    $info=publicProxyInfo();
    if ($info===false) {
        sendJson(['ok'=>false,'error'=>'PROXY_INFO_UNAVAILABLE'],503);
        return;
    }
    $networkEvent['outcome']='OK';
    sendJson(array_merge(['ok'=>true,'protocol'=>1],$info));
}

function runProxyHelloOperation(array $input) {
    global $gateway,$networkEvent;

    $networkEvent['route']='proxyHello';
    if ($gateway['proxyId']!==$gateway['bootstrapId'] || !isset($input['protocol'],$input['bootstrapId']) || $input['protocol']!==1 || $input['bootstrapId']!==$gateway['bootstrapId']) {sendJson(['ok'=>false,'error'=>'INVALID_PROXY_HELLO'],400);return;}
    $error='';
    $directory=updateBootstrapDirectory($input,$error);
    if ($directory===false) {sendJson(['ok'=>false,'error'=>$error===''?'PROXY_HELLO_FAILED':$error],503);return;}
    $url=isset($input['proxyUrl'])?normalizeDirectoryProxyUrl($input['proxyUrl']):false;
    $networkEvent['outcome']=$url!==false && isset($directory['proxies'][$url])?$directory['proxies'][$url]['status']:'CANDIDATE';
    sendJson(proxyDirectoryEnvelope($directory));
}

function runProxyDirectoryOperation() {
    global $gateway,$networkEvent;

    $networkEvent['route']='proxyDirectory';
    $error='';
    if ($gateway['proxyId']===$gateway['bootstrapId']) {
        $directory=readProxyDirectory($gateway['proxyDirectoryFile'],null,$error);
        if ($directory===false) {$directory=refreshBootstrapSelf($error);}
        $outcome='BOOTSTRAP';
    } else {
        $modified=is_file($gateway['proxyDirectoryFile'])?@filemtime($gateway['proxyDirectoryFile']):false;
        $fresh=is_int($modified) && $modified+CC_PROXY_DIRECTORY_CACHE_SECONDS>time();
        $directory=$fresh?readProxyDirectory($gateway['proxyDirectoryFile'],null,$error):false;
        $outcome='CACHE';
        if (is_array($directory)) {$networkEvent['directoryCacheHit']=1;}
        if ($directory===false) {
            $networkEvent['directoryCentralFetch']=1;
            $directory=requestBootstrapDirectory($error);
            $outcome='CENTRAL';
            if ($directory===false) {
                $networkEvent['directoryCentralError']=1;
                $cacheError='';
                $directory=readProxyDirectory($gateway['proxyDirectoryFile'],null,$cacheError);
                $outcome='STALE_CACHE';
                if (is_array($directory)) {$networkEvent['directoryCacheHit']=1;}
                if ($directory===false && $cacheError!=='') {$error=$cacheError;}
            }
        }
    }
    if ($directory===false) {sendJson(['ok'=>false,'error'=>'PROXY_DIRECTORY_UNAVAILABLE','reason'=>$error===''?'UNKNOWN':substr($error,0,64)],503);return;}
    $networkEvent['outcome']=$outcome;
    sendJson(proxyDirectoryEnvelope($directory));
}

function orderRotsForRouting(array $rots) {
    $ranked=[];
    $best=null;
    foreach ($rots as $rot) {
        if (isset($rot['statusLatencyMs']) && is_numeric($rot['statusLatencyMs']) && $rot['statusLatencyMs']>0) {
            $best=$best===null?(float)$rot['statusLatencyMs']:min($best,(float)$rot['statusLatencyMs']);
        }
    }
    foreach ($rots as $rot) {
        $latency=isset($rot['statusLatencyMs']) && is_numeric($rot['statusLatencyMs'])?(float)$rot['statusLatencyMs']:0;
        $weight=1.0;
        if ($best!==null && $latency>$best*1.25+20) {$weight=max(0.15,$best/$latency);}
        $random=max(1,mt_rand())/mt_getrandmax();
        $ranked[]=['score'=>-log($random)/$weight,'rot'=>$rot];
    }
    usort($ranked,function($left,$right) {
        if ($left['score']===$right['score']) {return 0;}
        return $left['score']<$right['score']?-1:1;
    });
    return array_map(function($item) {return $item['rot'];},$ranked);
}

function networkHourKey($hourStart) {
    return gmdate('Ymd\\TH0000\\Z',$hourStart);
}

function networkHourStart($hourUTC) {
    if (!is_string($hourUTC) || !preg_match('/^[0-9]{8}T[0-9]{2}0000Z$/',$hourUTC)) {return false;}
    $year=(int)substr($hourUTC,0,4);
    $month=(int)substr($hourUTC,4,2);
    $day=(int)substr($hourUTC,6,2);
    $hour=(int)substr($hourUTC,9,2);
    if (!checkdate($month,$day,$year) || $hour>23) {return false;}
    $value=gmmktime($hour,0,0,$month,$day,$year);
    return is_int($value) && networkHourKey($value)===$hourUTC?$value:false;
}

function emptyNetworkSummary() {
    $summary=[];
    foreach (array_slice(networkSummaryFields(),2) as $field) {$summary[$field]=0;}
    return $summary;
}

function emptyNetworkCoin() {
    $coin=[];
    foreach (array_slice(networkCoinFields(),1) as $field) {$coin[$field]=0;}
    return $coin;
}

function newNetworkHourAggregate($hourStart,$now) {
    return ['version'=>CC_PROXY_NETWORK_METRIC_VERSION,'hourStart'=>$hourStart,'createdAt'=>$now,'updatedAt'=>$now,'summary'=>emptyNetworkSummary(),'coins'=>[]];
}

function validNetworkHourAggregate($value,$hourStart) {
    if (!is_array($value) || !isset($value['version'],$value['hourStart'],$value['createdAt'],$value['updatedAt'],$value['summary'],$value['coins']) || $value['version']!==CC_PROXY_NETWORK_METRIC_VERSION || $value['hourStart']!==$hourStart || !is_int($value['createdAt']) || !is_int($value['updatedAt']) || !is_array($value['summary']) || !is_array($value['coins'])) {return false;}
    foreach (array_slice(networkSummaryFields(),2) as $field) {if (!isset($value['summary'][$field]) || !is_int($value['summary'][$field]) || $value['summary'][$field]<0) {return false;}}
    foreach ($value['coins'] as $coin=>$record) {
        if (!is_string($coin) || !preg_match('/^[A-Z0-9]{2,10}$/',$coin) || !is_array($record)) {return false;}
        foreach (array_slice(networkCoinFields(),1) as $field) {if (!isset($record[$field]) || !is_int($record[$field]) || $record[$field]<0) {return false;}}
    }
    return true;
}

function incrementNetworkMetric(array &$record,$field,$amount=1) {
    $amount=is_int($amount)?$amount:(int)$amount;
    if ($amount>0 && isset($record[$field])) {$record[$field]+=$amount;}
}

function updateNetworkHourAggregate($callback,$now=null) {
    global $gateway;

    if (!is_string($gateway['networkHourDirectory']) || !is_dir($gateway['networkHourDirectory']) || !is_writable($gateway['networkHourDirectory'])) {return false;}
    $now=is_int($now)?$now:time();
    $hourStart=(int)(floor($now/3600)*3600);
    $path=$gateway['networkHourDirectory'].'/'.networkHourKey($hourStart).'.json';
    $handle=@fopen($path,'c+');
    if ($handle===false || !flock($handle,LOCK_EX)) {if (is_resource($handle)) {fclose($handle);}return false;}
    @chmod($path,0600);
    rewind($handle);
    $raw=stream_get_contents($handle,CC_PROXY_NETWORK_HOUR_MAX_BYTES*4);
    $value=is_string($raw) && trim($raw)!==''?json_decode($raw,true):newNetworkHourAggregate($hourStart,$now);
    if (!validNetworkHourAggregate($value,$hourStart)) {flock($handle,LOCK_UN);fclose($handle);return false;}
    $callback($value);
    $value['updatedAt']=$now;
    $encoded=json_encode($value,JSON_UNESCAPED_SLASHES);
    $ok=$encoded!==false && rewind($handle) && ftruncate($handle,0) && writeAll($handle,$encoded."\n") && fflush($handle);
    flock($handle,LOCK_UN);
    fclose($handle);
    return $ok;
}

function cleanupNetworkLogs() {
    global $gateway;

    if (!is_string($gateway['networkLogCleanup']) || !is_file($gateway['networkLogCleanup']) || !is_writable($gateway['networkLogCleanup'])) {return;}
    $today=gmdate('Y-m-d');
    $size=@filesize($gateway['networkLogCleanup']);
    $modified=@filemtime($gateway['networkLogCleanup']);
    if (is_int($size) && $size>0 && is_int($modified) && gmdate('Y-m-d',$modified)===$today) {return;}
    $handle=@fopen($gateway['networkLogCleanup'],'c+');
    if ($handle===false || !flock($handle,LOCK_EX|LOCK_NB)) {if (is_resource($handle)) {fclose($handle);}return;}
    rewind($handle);
    $last=trim((string)stream_get_contents($handle,32));
    if ($last!==$today) {
        $cutoff=gmdate('Y-m-d',time()-(CC_PROXY_NETWORK_LOG_RETENTION_DAYS-1)*86400);
        $entries=@scandir($gateway['networkLogDirectory']);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if (preg_match('/^network-([0-9]{4}-[0-9]{2}-[0-9]{2})\\.log$/',$entry,$matches) && $matches[1]<$cutoff) {@unlink($gateway['networkLogDirectory'].'/'.$entry);}
            }
        }
        if (is_file($gateway['legacyNetworkLog'])) {
            $modified=@filemtime($gateway['legacyNetworkLog']);
            if (is_int($modified) && $modified<time()-CC_PROXY_NETWORK_LOG_RETENTION_DAYS*86400) {@unlink($gateway['legacyNetworkLog']);}
        }
        rewind($handle);
        ftruncate($handle,0);
        writeAll($handle,$today."\n");
        fflush($handle);
    }
    flock($handle,LOCK_UN);
    fclose($handle);
}

function recordNetworkEntry(array $entry,$logged) {
    $walletRoutes=['proxyDirectory','state','history','broadcast','status','zeroConfirmation','zeroConfirmationObserver'];
    $coinRoutes=['state','history','broadcast','status','zeroConfirmation','zeroConfirmationObserver'];
    $route=isset($entry['route'])?$entry['route']:'invalid';
    $wallet=in_array($route,$walletRoutes,true);
    $coinBound=in_array($route,$coinRoutes,true) && isset($entry['coin']) && is_string($entry['coin']) && preg_match('/^[A-Z0-9]{2,10}$/',$entry['coin']);
    $ok=isset($entry['httpStatus']) && $entry['httpStatus']>=200 && $entry['httpStatus']<300;
    updateNetworkHourAggregate(function(&$hour) use ($entry,$logged,$route,$wallet,$coinBound,$ok) {
        $summary=&$hour['summary'];
        if ($logged) {incrementNetworkMetric($summary,'logLines');}
        if ($wallet) {
            incrementNetworkMetric($summary,'walletRequests');
            incrementNetworkMetric($summary,$ok?'walletOk':'walletErrors');
            incrementNetworkMetric($summary,'walletInBytes',isset($entry['clientRequestBytes'])?$entry['clientRequestBytes']:0);
            incrementNetworkMetric($summary,'walletOutBytes',isset($entry['clientResponseBytes'])?$entry['clientResponseBytes']:0);
        }
        if ($route==='proxyDirectory') {
            incrementNetworkMetric($summary,'directoryRequests');
            if (!empty($entry['directoryCacheHit'])) {incrementNetworkMetric($summary,'directoryCacheHits');}
            if (!empty($entry['directoryCentralFetch'])) {incrementNetworkMetric($summary,'directoryCentralFetches');}
            if (!empty($entry['directoryCentralError'])) {incrementNetworkMetric($summary,'directoryCentralErrors');}
        }
        if ($route==='rotRegister') {
            incrementNetworkMetric($summary,'rotRegistrations');
            if (!$ok) {incrementNetworkMetric($summary,'rotRegistrationErrors');}
            incrementNetworkMetric($summary,'rotRegistrationInBytes',isset($entry['clientRequestBytes'])?$entry['clientRequestBytes']:0);
            incrementNetworkMetric($summary,'rotRegistrationOutBytes',isset($entry['clientResponseBytes'])?$entry['clientResponseBytes']:0);
        }
        if ($route==='rotRegistrationStatus') {
            incrementNetworkMetric($summary,'rotStatusRequests');
            incrementNetworkMetric($summary,'rotStatusBytes',(isset($entry['clientRequestBytes'])?$entry['clientRequestBytes']:0)+(isset($entry['clientResponseBytes'])?$entry['clientResponseBytes']:0));
        }
        incrementNetworkMetric($summary,'rotCalls',isset($entry['attempts'])?$entry['attempts']:0);
        incrementNetworkMetric($summary,'rotInBytes',isset($entry['rotRequestBytes'])?$entry['rotRequestBytes']:0);
        incrementNetworkMetric($summary,'rotOutBytes',isset($entry['rotResponseBytes'])?$entry['rotResponseBytes']:0);
        if (!$coinBound) {return;}
        $coin=$entry['coin'];
        if (!isset($hour['coins'][$coin])) {$hour['coins'][$coin]=emptyNetworkCoin();}
        $record=&$hour['coins'][$coin];
        incrementNetworkMetric($record,'walletRequests');
        incrementNetworkMetric($record,$ok?'walletOk':'walletErrors');
        incrementNetworkMetric($record,'walletInBytes',isset($entry['clientRequestBytes'])?$entry['clientRequestBytes']:0);
        incrementNetworkMetric($record,'walletOutBytes',isset($entry['clientResponseBytes'])?$entry['clientResponseBytes']:0);
        if ($route==='state' && isset($entry['outcome']) && $entry['outcome']==='READY_FULL') {incrementNetworkMetric($record,'fullState');}
        if ($route==='state' && isset($entry['outcome']) && $entry['outcome']==='READY_DELTA') {incrementNetworkMetric($record,'deltaState');}
        if ($route==='zeroConfirmation' || $route==='zeroConfirmationObserver') {incrementNetworkMetric($record,'zeroConfirmationRequests');}
        if ($route==='broadcast') {
            incrementNetworkMetric($record,'broadcastAttempts');
            incrementNetworkMetric($record,$ok?'broadcastOk':'broadcastErrors');
        }
        incrementNetworkMetric($record,'rotCalls',isset($entry['attempts'])?$entry['attempts']:0);
        incrementNetworkMetric($record,'rotOk',isset($entry['rotOkCount'])?$entry['rotOkCount']:0);
        incrementNetworkMetric($record,'rotErrors',isset($entry['rotErrorCount'])?$entry['rotErrorCount']:0);
        incrementNetworkMetric($record,'rotTimeouts',isset($entry['rotTimeoutCount'])?$entry['rotTimeoutCount']:0);
        incrementNetworkMetric($record,'rotInBytes',isset($entry['rotRequestBytes'])?$entry['rotRequestBytes']:0);
        incrementNetworkMetric($record,'rotOutBytes',isset($entry['rotResponseBytes'])?$entry['rotResponseBytes']:0);
    });
}

function recordCentralTraffic(array $traffic,$ok) {
    updateNetworkHourAggregate(function(&$hour) use ($traffic,$ok) {
        $summary=&$hour['summary'];
        incrementNetworkMetric($summary,'centralRequests');
        if (!$ok) {incrementNetworkMetric($summary,'centralErrors');}
        incrementNetworkMetric($summary,'centralInBytes',isset($traffic['responseBytes'])?$traffic['responseBytes']:0);
        incrementNetworkMetric($summary,'centralOutBytes',isset($traffic['requestBytes'])?$traffic['requestBytes']:0);
    });
}

function writeNetworkLog($json,$status) {
    global $gateway,$networkEvent;

    if (!is_array($networkEvent)) {return;}
    $entry=$networkEvent;
    $entry['proxyId']=$gateway['proxyId'];
    $entry['coin']=$gateway['coin'];
    $entry['clientResponseBytes']=strlen($json);
    $entry['payloadBytesTotal']=$entry['clientRequestBytes']+$entry['clientResponseBytes']+$entry['rotRequestBytes']+$entry['rotResponseBytes'];
    $entry['httpStatus']=$status;
    $entry['relayMs']=(int)round((microtime(true)-$entry['started'])*1000);
    $entry['outcome']=isset($entry['outcome'])?$entry['outcome']:'ERROR';
    unset($entry['started']);
    $line=json_encode($entry,JSON_UNESCAPED_SLASHES);
    $logged=false;
    if ($line!==false && is_string($gateway['networkLogDirectory']) && is_dir($gateway['networkLogDirectory']) && is_writable($gateway['networkLogDirectory'])) {
        $path=$gateway['networkLogDirectory'].'/network-'.gmdate('Y-m-d').'.log';
        $logged=@file_put_contents($path,$line."\n",FILE_APPEND|LOCK_EX)!==false;
        if ($logged) {@chmod($path,0600);}
    }
    recordNetworkEntry($entry,$logged);
    cleanupNetworkLogs();
}

function writeNetworkHourRejection(array $input,$reason) {
    global $gateway;

    if ($gateway['proxyId']!==$gateway['bootstrapId'] || !is_string($gateway['networkInbox'])) {return false;}
    $error='';
    $directory=$gateway['networkInbox'].'/rejections';
    if (!createPrivateDirectory($directory,$error)) {warnTelemetry('NETWORK_HOUR_REJECTION_LOG_UNAVAILABLE');return false;}
    $proxyId=isset($input['proxyId']) && is_string($input['proxyId']) && preg_match('/^[A-Za-z0-9._-]{3,64}$/',$input['proxyId'])?$input['proxyId']:null;
    $hourUTC=isset($input['hourUTC']) && is_string($input['hourUTC']) && preg_match('/^[0-9]{8}T[0-9]{2}0000Z$/',$input['hourUTC'])?$input['hourUTC']:null;
    $digest=isset($input['digest']) && is_string($input['digest']) && preg_match('/^[0-9a-f]{64}$/',$input['digest'])?$input['digest']:null;
    $reason=is_string($reason) && preg_match('/^[A-Z0-9_]{1,64}$/',$reason)?$reason:'NETWORK_HOUR_REJECTED';
    $entry=['receivedUTC'=>gmdate('Y-m-d\TH:i:s\Z'),'proxyId'=>$proxyId,'hourUTC'=>$hourUTC,'reason'=>$reason,'digest'=>$digest];
    $line=json_encode($entry,JSON_UNESCAPED_SLASHES);
    if (!is_string($line)) {return false;}
    $path=$directory.'/rejections-'.gmdate('Y-m-d').'.log';
    $handle=@fopen($path,'c+');
    if ($handle===false || !flock($handle,LOCK_EX)) {if (is_resource($handle)) {fclose($handle);}warnTelemetry('NETWORK_HOUR_REJECTION_LOG_UNAVAILABLE');return false;}
    @chmod($path,0600);
    $size=fstat($handle);
    $bytes=is_array($size) && isset($size['size'])?(int)$size['size']:CC_PROXY_NETWORK_REJECTION_MAX_BYTES;
    $ok=false;
    if ($bytes+strlen($line)+1<=CC_PROXY_NETWORK_REJECTION_MAX_BYTES && fseek($handle,0,SEEK_END)===0) {$ok=writeAll($handle,$line."\n") && fflush($handle);}
    flock($handle,LOCK_UN);
    fclose($handle);
    if (!$ok && $bytes<CC_PROXY_NETWORK_REJECTION_MAX_BYTES) {warnTelemetry('NETWORK_HOUR_REJECTION_LOG_WRITE_FAILED');}
    return $ok;
}

function networkMetricInteger($value) {
    return is_string($value) && preg_match('/^(?:0|[1-9][0-9]{0,17})$/',$value) && (float)$value<=PHP_INT_MAX;
}

function validateNetworkHourRecord($raw,$hourUTC,&$coinCount) {
    global $coinConfiguration;

    $coinCount=0;
    if (!is_string($raw) || $raw==='' || strlen($raw)>CC_PROXY_NETWORK_HOUR_MAX_BYTES || substr($raw,-1)!=="\n") {return false;}
    $lines=explode("\n",rtrim($raw,"\n"));
    if (count($lines)<1 || count($lines)>count($coinConfiguration)+1) {return false;}
    $summary=explode('|',$lines[0]);
    if (count($summary)!==count(networkSummaryFields()) || $summary[0]!==strval(CC_PROXY_NETWORK_METRIC_VERSION) || $summary[1]!==$hourUTC) {return false;}
    for ($index=2;$index<count($summary);$index++) {if (!networkMetricInteger($summary[$index])) {return false;}}
    $summaryValues=array_map('intval',array_slice($summary,2));
    $summaryRecord=array_combine(array_slice(networkSummaryFields(),2),$summaryValues);
    if ($summaryRecord['coveredSeconds']<1 || $summaryRecord['coveredSeconds']>3600 || $summaryRecord['walletOk']+$summaryRecord['walletErrors']!==$summaryRecord['walletRequests'] || $summaryRecord['directoryCacheHits']>$summaryRecord['directoryRequests'] || $summaryRecord['directoryCentralFetches']>$summaryRecord['directoryRequests'] || $summaryRecord['directoryCentralErrors']>$summaryRecord['directoryCentralFetches'] || $summaryRecord['rotRegistrationErrors']>$summaryRecord['rotRegistrations'] || $summaryRecord['centralErrors']>$summaryRecord['centralRequests']) {return false;}
    $seen=[];
    foreach (array_slice($lines,1) as $line) {
        $parts=explode('|',$line);
        if (count($parts)!==count(networkCoinFields()) || !isset($coinConfiguration[$parts[0]]) || isset($seen[$parts[0]])) {return false;}
        for ($index=1;$index<count($parts);$index++) {if (!networkMetricInteger($parts[$index])) {return false;}}
        $values=array_map('intval',array_slice($parts,1));
        $record=array_combine(array_slice(networkCoinFields(),1),$values);
        if ($record['walletOk']+$record['walletErrors']!==$record['walletRequests'] || $record['fullState']+$record['deltaState']>$record['walletRequests'] || $record['broadcastOk']+$record['broadcastErrors']!==$record['broadcastAttempts'] || $record['rotOk']+$record['rotErrors']!==$record['rotCalls'] || $record['rotTimeouts']>$record['rotErrors']) {return false;}
        $seen[$parts[0]]=true;
        $coinCount++;
    }
    return true;
}

function discardedNetworkHourResponse(array $input,$reason) {
    global $gateway;

    $discardable=['INVALID_NETWORK_HOUR','NETWORK_HOUR_PROXY_NOT_OK','INVALID_NETWORK_HOUR_RECORD','NETWORK_HOUR_ARCHIVE_CONFLICT'];
    if (!is_string($reason) || !in_array($reason,$discardable,true)) {return false;}
    $required=['protocol','bootstrapId','proxyId','proxyUrl','sentAt','hourUTC','digest','record'];
    foreach ($required as $key) {if (!array_key_exists($key,$input)) {return false;}}
    if ($input['protocol']!==2 || !is_string($input['bootstrapId']) || !hash_equals($gateway['bootstrapId'],$input['bootstrapId']) || !is_string($input['proxyId']) || !preg_match('/^[A-Za-z0-9._-]{3,64}$/',$input['proxyId'])) {return false;}
    $url=normalizeDirectoryProxyUrl($input['proxyUrl']);
    $urlProxyId=$url===false?false:proxyIdFromDirectoryUrl($url);
    if ($url===false || $urlProxyId===false || !hash_equals($input['proxyId'],$urlProxyId) || !is_int($input['sentAt']) || !is_string($input['hourUTC']) || !preg_match('/^[0-9]{8}T[0-9]{2}0000Z$/',$input['hourUTC']) || !is_string($input['digest']) || !preg_match('/^[0-9a-f]{64}$/',$input['digest']) || !is_string($input['record']) || strlen($input['record'])>CC_PROXY_NETWORK_HOUR_MAX_BYTES || !hash_equals($input['digest'],hash('sha256',$input['record']))) {return false;}
    return [
        'ok'=>true,
        'protocol'=>2,
        'version'=>CC_PROXY_NETWORK_METRIC_VERSION,
        'hourUTC'=>$input['hourUTC'],
        'digest'=>$input['digest'],
        'acceptedCoins'=>0,
        'stored'=>false,
        'discarded'=>true,
        'discardReason'=>$reason
    ];
}

function storeNetworkHourPayload(array $input,&$error) {
    global $gateway;

    $error='';
    if ($gateway['proxyId']!==$gateway['bootstrapId']) {$error='NETWORK_HOUR_NOT_BOOTSTRAP';return false;}
    $required=['protocol','bootstrapId','proxyId','proxyUrl','sentAt','hourUTC','digest','record'];
    foreach ($required as $key) {if (!array_key_exists($key,$input)) {$error='INVALID_NETWORK_HOUR';return false;}}
    if ($input['protocol']!==2 || !is_string($input['bootstrapId']) || !hash_equals($gateway['bootstrapId'],$input['bootstrapId']) || !is_string($input['proxyId']) || !preg_match('/^[A-Za-z0-9._-]{3,64}$/',$input['proxyId'])) {$error='INVALID_NETWORK_HOUR';return false;}
    $url=normalizeDirectoryProxyUrl($input['proxyUrl']);
    $urlProxyId=$url===false?false:proxyIdFromDirectoryUrl($url);
    if ($url===false || $urlProxyId===false || !hash_equals($input['proxyId'],$urlProxyId) || !is_int($input['sentAt']) || abs(time()-$input['sentAt'])>7200 || !is_string($input['hourUTC']) || !preg_match('/^[0-9]{8}T[0-9]{2}0000Z$/',$input['hourUTC']) || !is_string($input['digest']) || !preg_match('/^[0-9a-f]{64}$/',$input['digest']) || !is_string($input['record']) || strlen($input['record'])>CC_PROXY_NETWORK_HOUR_MAX_BYTES || !hash_equals($input['digest'],hash('sha256',$input['record']))) {$error='INVALID_NETWORK_HOUR';return false;}
    $hourStart=networkHourStart($input['hourUTC']);
    $currentHour=(int)(floor(time()/3600)*3600);
    if (!is_int($hourStart) || networkHourKey($hourStart)!==$input['hourUTC'] || $hourStart>=$currentHour || $hourStart<time()-8*86400) {$error='INVALID_NETWORK_HOUR';return false;}
    $directory=readProxyDirectory($gateway['proxyDirectoryFile'],null,$error);
    if ($directory===false || !isset($directory['proxies'][$url]) || $directory['proxies'][$url]['status']!=='OK') {if ($error==='') {$error='NETWORK_HOUR_PROXY_NOT_OK';}return false;}
    $coinCount=0;
    if (!validateNetworkHourRecord($input['record'],$input['hourUTC'],$coinCount)) {$error='INVALID_NETWORK_HOUR_RECORD';return false;}
    if (!ensureNetworkMetricDefinition($error)) {return false;}
    if (!createPrivateDirectory($gateway['networkInbox'],$error)) {return false;}
    $proxyDirectory=$gateway['networkInbox'].'/'.$input['proxyId'];
    if (!createPrivateDirectory($proxyDirectory,$error)) {return false;}
    $file=CC_PROXY_NETWORK_METRIC_VERSION.'_'.$input['hourUTC'];
    $path=$proxyDirectory.'/'.$file;
    if (is_file($path)) {
        $existing=@file_get_contents($path);
        if (!is_string($existing) || !hash_equals($input['digest'],hash('sha256',$existing))) {$error='NETWORK_HOUR_ARCHIVE_CONFLICT';return false;}
    } elseif (!atomicWriteRaw($path,$input['record'],$error)) {return false;}
    return ['ok'=>true,'protocol'=>2,'version'=>CC_PROXY_NETWORK_METRIC_VERSION,'hourUTC'=>$input['hourUTC'],'digest'=>$input['digest'],'acceptedCoins'=>$coinCount];
}

function runNetworkHourOperation(array $input) {
    global $networkEvent;

    $networkEvent['route']='networkHour';
    $error='';
    $result=storeNetworkHourPayload($input,$error);
    if ($result===false) {
        $reason=$error===''?'NETWORK_HOUR_REJECTED':$error;
        writeNetworkHourRejection($input,$reason);
        $discarded=discardedNetworkHourResponse($input,$reason);
        if ($discarded!==false) {
            $networkEvent['outcome']='DISCARDED';
            sendJson($discarded);
            return;
        }
        sendJson(['ok'=>false,'error'=>$reason],422);
        return;
    }
    $networkEvent['outcome']='OK';
    sendJson($result);
}

function readNetworkHourWatch($handle) {
    rewind($handle);
    $raw=stream_get_contents($handle,16385);
    $empty=['version'=>2,'nextAttemptAt'=>0,'lastSuccessAt'=>0];
    if (!is_string($raw) || trim($raw)==='') {return $empty;}
    $value=json_decode($raw,true);
    if (!is_array($value) || !isset($value['version'],$value['nextAttemptAt'],$value['lastSuccessAt']) || $value['version']!==2 || !is_int($value['nextAttemptAt']) || $value['nextAttemptAt']<0 || !is_int($value['lastSuccessAt']) || $value['lastSuccessAt']<0) {return $empty;}
    return $value;
}

function writeNetworkHourWatch($handle,array $value) {
    $raw=json_encode($value,JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT);
    if ($raw===false || !rewind($handle) || !ftruncate($handle,0) || !writeAll($handle,$raw."\n") || !fflush($handle)) {return false;}
    return true;
}

function releaseClientResponse() {
    static $released=false;

    if (!$released && function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();
        $released=true;
    }
}

function readDirectoryReportWatch($handle) {
    rewind($handle);
    $raw=stream_get_contents($handle,4097);
    $empty=['version'=>1,'reportedDigest'=>'','nextAttemptAt'=>0,'lastSuccessAt'=>0];
    if (!is_string($raw) || trim($raw)==='') {return $empty;}
    $value=json_decode($raw,true);
    if (!is_array($value) || !isset($value['version'],$value['reportedDigest'],$value['nextAttemptAt'],$value['lastSuccessAt']) || $value['version']!==1 || !is_string($value['reportedDigest']) || $value['reportedDigest']!=='' && !preg_match('/^[0-9a-f]{64}$/',$value['reportedDigest']) || !is_int($value['nextAttemptAt']) || $value['nextAttemptAt']<0 || !is_int($value['lastSuccessAt']) || $value['lastSuccessAt']<0) {return $empty;}
    return $value;
}

function writeDirectoryReportWatch($handle,array $value) {
    $raw=json_encode($value,JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT);
    if ($raw===false || !rewind($handle) || !ftruncate($handle,0) || !writeAll($handle,$raw."\n") || !fflush($handle)) {return false;}
    return true;
}

function finishDirectoryReport() {
    global $gateway,$directoryReportSuccessDigest;

    if ($gateway['operatorConfigurationError']!=='' || !is_string($gateway['proxyDirectoryReport']) || $gateway['proxyDirectoryReport']==='' || $gateway['bootstrapId']===false || $gateway['bootstrapUrl']===false || $gateway['publicUrl']===false) {return;}
    $handle=@fopen($gateway['proxyDirectoryReport'],'c+');
    if ($handle===false || !flock($handle,LOCK_EX|LOCK_NB)) {if (is_resource($handle)) {fclose($handle);}return;}
    @chmod($gateway['proxyDirectoryReport'],0600);
    $watch=readDirectoryReportWatch($handle);
    $counts=directoryRotCounts();
    $digest=directoryCountsDigest($counts);
    if ($digest===false) {flock($handle,LOCK_UN);fclose($handle);return;}
    $now=time();
    if (is_string($directoryReportSuccessDigest) && hash_equals($digest,$directoryReportSuccessDigest)) {
        $watch['reportedDigest']=$digest;
        $watch['nextAttemptAt']=0;
        $watch['lastSuccessAt']=$now;
        writeDirectoryReportWatch($handle,$watch);
        flock($handle,LOCK_UN);
        fclose($handle);
        return;
    }
    if ($watch['reportedDigest']!=='' && hash_equals($watch['reportedDigest'],$digest)) {flock($handle,LOCK_UN);fclose($handle);return;}
    if ($now<$watch['nextAttemptAt']) {flock($handle,LOCK_UN);fclose($handle);return;}
    releaseClientResponse();
    $error='';
    if ($gateway['proxyId']===$gateway['bootstrapId']) {
        $directory=refreshBootstrapSelf($error);
    } else {
        $directory=requestBootstrapDirectory($error,2,$counts);
    }
    if (is_array($directory)) {
        $watch['reportedDigest']=$digest;
        $watch['nextAttemptAt']=0;
        $watch['lastSuccessAt']=$now;
    } else {
        $watch['nextAttemptAt']=$now+CC_PROXY_DIRECTORY_REPORT_RETRY;
    }
    writeDirectoryReportWatch($handle,$watch);
    flock($handle,LOCK_UN);
    fclose($handle);
}

function normalizedXHelpUrl($value) {
    if (!is_string($value) || $value==='' || strlen($value)>512 || preg_match('/[\x00-\x20]/',$value)) {return false;}
    $parts=parse_url($value);
    if (!is_array($parts) || !isset($parts['scheme'],$parts['host'],$parts['path']) || strtolower($parts['scheme'])!=='https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) && $parts['port']!==443) {return false;}
    $host=strtolower($parts['host']);
    if (!in_array($host,['x.com','www.x.com','twitter.com','www.twitter.com'],true) || $parts['path']==='' || $parts['path'][0]!=='/') {return false;}
    return $value;
}

function normalizedXHelpConfiguration($value) {
    $keys=['feedback','getCoins','spendAccept','community','walletProblem'];
    if (!is_array($value) || !configurationKeys($value,['version','help']) || $value['version']!==1 || !is_array($value['help']) || count($value['help'])<1 || count($value['help'])>count($keys)) {return false;}
    foreach (array_keys($value['help']) as $key) {if (!is_string($key) || !in_array($key,$keys,true)) {return false;}}
    $help=[];
    foreach ($keys as $key) {
        if (!array_key_exists($key,$value['help'])) {continue;}
        $url=normalizedXHelpUrl($value['help'][$key]);
        if ($url===false) {return false;}
        $help[$key]=$url;
    }
    return ['version'=>1,'help'=>$help];
}

function readXHelpConfiguration($path,&$digest,&$sourceDigest,&$error) {
    $digest='';
    $sourceDigest='';
    $error='';
    if (!is_string($path) || !is_file($path) || is_link($path)) {$error='XHELP_CONFIGURATION_UNAVAILABLE';return false;}
    $size=@filesize($path);
    if (!is_int($size) || $size<2 || $size>CC_PROXY_XHELP_MAX_BYTES) {$error='XHELP_CONFIGURATION_INVALID';return false;}
    $raw=@file_get_contents($path);
    if (!is_string($raw) || strlen($raw)>CC_PROXY_XHELP_MAX_BYTES) {$error='XHELP_CONFIGURATION_UNAVAILABLE';return false;}
    $sourceDigest=hash('sha256',$raw);
    $value=json_decode($raw,true);
    $configuration=json_last_error()===JSON_ERROR_NONE?normalizedXHelpConfiguration($value):false;
    if ($configuration===false) {$error='XHELP_CONFIGURATION_INVALID';return false;}
    $canonical=json_encode($configuration,JSON_UNESCAPED_SLASHES);
    if (!is_string($canonical)) {$error='XHELP_CONFIGURATION_INVALID';return false;}
    $digest=hash('sha256',$canonical);
    return $configuration;
}

function readXHelpReportWatch($handle) {
    rewind($handle);
    $raw=stream_get_contents($handle,4097);
    $empty=['version'=>1,'reportedDigest'=>'','attemptedDigest'=>'','nextAttemptAt'=>0,'lastSuccessAt'=>0];
    if (!is_string($raw) || trim($raw)==='') {return $empty;}
    $value=json_decode($raw,true);
    if (!is_array($value) || !isset($value['version'],$value['reportedDigest'],$value['attemptedDigest'],$value['nextAttemptAt'],$value['lastSuccessAt']) || $value['version']!==1 || !is_string($value['reportedDigest']) || $value['reportedDigest']!=='' && !preg_match('/^[0-9a-f]{64}$/',$value['reportedDigest']) || !is_string($value['attemptedDigest']) || $value['attemptedDigest']!=='' && !preg_match('/^[0-9a-f]{64}$/',$value['attemptedDigest']) || !is_int($value['nextAttemptAt']) || $value['nextAttemptAt']<0 || !is_int($value['lastSuccessAt']) || $value['lastSuccessAt']<0) {return $empty;}
    return $value;
}

function writeXHelpReportWatch($handle,array $value) {
    $raw=json_encode($value,JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT);
    if ($raw===false || !rewind($handle) || !ftruncate($handle,0) || !writeAll($handle,$raw."\n") || !fflush($handle)) {return false;}
    return true;
}

function storeXHelpReport(array $input,&$error) {
    global $gateway;

    $error='';
    $required=['operation','protocol','bootstrapId','proxyId','proxyUrl','sentAt','digest','tweets'];
    if ($gateway['proxyId']!==$gateway['bootstrapId'] || !configurationKeys($input,$required)) {$error='INVALID_XHELP_REPORT';return false;}
    if ($input['operation']!=='xHelpReport' || $input['protocol']!==1 || !is_string($input['bootstrapId']) || !hash_equals($gateway['bootstrapId'],$input['bootstrapId']) || !is_string($input['proxyId']) || !preg_match('/^[A-Za-z0-9._-]{3,64}$/',$input['proxyId']) || !is_int($input['sentAt']) || abs(time()-$input['sentAt'])>7200 || !is_string($input['digest']) || !preg_match('/^[0-9a-f]{64}$/',$input['digest'])) {$error='INVALID_XHELP_REPORT';return false;}
    $url=normalizeDirectoryProxyUrl($input['proxyUrl']);
    $urlProxyId=$url===false?false:proxyIdFromDirectoryUrl($url);
    if ($url===false || $urlProxyId===false || !hash_equals($input['proxyId'],$urlProxyId)) {$error='INVALID_XHELP_REPORT';return false;}
    $tweets=normalizedXHelpConfiguration($input['tweets']);
    $canonical=$tweets===false?false:json_encode($tweets,JSON_UNESCAPED_SLASHES);
    if (!is_string($canonical) || !hash_equals($input['digest'],hash('sha256',$canonical))) {$error='INVALID_XHELP_REPORT';return false;}
    $directory=readProxyDirectory($gateway['proxyDirectoryFile'],null,$error);
    if ($directory===false || !isset($directory['proxies'][$url]) || $directory['proxies'][$url]['status']!=='OK') {if ($error==='') {$error='XHELP_PROXY_NOT_OK';}return false;}
    $proxyDirectory=$gateway['xHelpDirectory'].'/'.$input['proxyId'];
    if (!createPrivateDirectory($proxyDirectory,$error)) {return false;}
    $path=$proxyDirectory.'/tweets.json';
    if (is_link($path) || file_exists($path) && !is_file($path)) {$error='XHELP_ARCHIVE_CONFLICT';return false;}
    if (is_file($path)) {
        $existing=readJsonFile($path,null,$error);
        $existingTweets=normalizedXHelpConfiguration($existing);
        if ($existingTweets===false) {$error='XHELP_ARCHIVE_CONFLICT';return false;}
        if ($existingTweets===$tweets) {return ['ok'=>true,'protocol'=>1,'proxyId'=>$input['proxyId'],'digest'=>$input['digest']];}
    }
    if (!atomicWriteJson($path,$tweets,$error)) {return false;}
    return ['ok'=>true,'protocol'=>1,'proxyId'=>$input['proxyId'],'digest'=>$input['digest']];
}

function runXHelpReportOperation(array $input) {
    global $networkEvent;

    $networkEvent['route']='xHelpReport';
    $error='';
    $result=storeXHelpReport($input,$error);
    if ($result===false) {sendJson(['ok'=>false,'error'=>$error===''?'XHELP_REPORT_REJECTED':$error],422);return;}
    $networkEvent['outcome']='OK';
    sendJson($result);
}

function finishXHelpReport() {
    global $gateway;

    if ($gateway['operatorConfigurationError']!=='' || !is_string($gateway['xHelpReport']) || $gateway['proxyId']===false || $gateway['bootstrapId']===false || $gateway['bootstrapUrl']===false || $gateway['publicUrl']===false) {return;}
    $handle=@fopen($gateway['xHelpReport'],'c+');
    if ($handle===false || !flock($handle,LOCK_EX|LOCK_NB)) {if (is_resource($handle)) {fclose($handle);}return;}
    @chmod($gateway['xHelpReport'],0600);
    $watch=readXHelpReportWatch($handle);
    $digest='';
    $sourceDigest='';
    $error='';
    $tweets=readXHelpConfiguration($gateway['xHelpSource'],$digest,$sourceDigest,$error);
    $now=time();
    if ($tweets===false) {
        $failureDigest=hash('sha256',$gateway['proxyId'].'|'.$gateway['publicUrl'].'|'.($sourceDigest!==''?$sourceDigest:$error));
        if (!hash_equals($watch['attemptedDigest'],$failureDigest) || $now>=$watch['nextAttemptAt']) {
            warnTelemetry($error===''?'XHELP_CONFIGURATION_INVALID':$error);
            $watch['attemptedDigest']=$failureDigest;
            $watch['nextAttemptAt']=$now+3600;
            writeXHelpReportWatch($handle,$watch);
        }
        flock($handle,LOCK_UN);
        fclose($handle);
        return;
    }
    $reportDigest=hash('sha256',$gateway['proxyId'].'|'.$gateway['publicUrl'].'|'.$digest);
    if ($watch['attemptedDigest']==='' || !hash_equals($watch['attemptedDigest'],$reportDigest)) {$watch['attemptedDigest']=$reportDigest;$watch['nextAttemptAt']=0;}
    if ($watch['reportedDigest']!=='' && hash_equals($watch['reportedDigest'],$reportDigest)) {writeXHelpReportWatch($handle,$watch);flock($handle,LOCK_UN);fclose($handle);return;}
    if ($now<$watch['nextAttemptAt']) {writeXHelpReportWatch($handle,$watch);flock($handle,LOCK_UN);fclose($handle);return;}
    releaseClientResponse();
    $payload=['operation'=>'xHelpReport','protocol'=>1,'bootstrapId'=>$gateway['bootstrapId'],'proxyId'=>$gateway['proxyId'],'proxyUrl'=>$gateway['publicUrl'],'sentAt'=>$now,'digest'=>$digest,'tweets'=>$tweets];
    if ($gateway['proxyId']===$gateway['bootstrapId']) {
        $response=storeXHelpReport($payload,$error);
    } else {
        $traffic=[];
        $response=postJsonDocument($gateway['bootstrapUrl'],$payload,$error,2,$traffic);
        recordCentralTraffic($traffic,is_array($response) && isset($response['ok']) && $response['ok']===true);
    }
    if (is_array($response) && isset($response['ok'],$response['digest']) && $response['ok']===true && is_string($response['digest']) && hash_equals($digest,$response['digest'])) {
        $watch['reportedDigest']=$reportDigest;
        $watch['lastSuccessAt']=$now;
        $watch['nextAttemptAt']=0;
    } else {
        $watch['nextAttemptAt']=$now+CC_PROXY_XHELP_REPORT_RETRY;
    }
    writeXHelpReportWatch($handle,$watch);
    flock($handle,LOCK_UN);
    fclose($handle);
}

function networkHourRecord(array $value) {
    $hourStart=$value['hourStart'];
    $hourUTC=networkHourKey($hourStart);
    $summary=$value['summary'];
    $summary['coveredSeconds']=max(1,min(3600,$hourStart+3600-max($hourStart,$value['createdAt'])));
    $summaryValues=[CC_PROXY_NETWORK_METRIC_VERSION,$hourUTC];
    foreach (array_slice(networkSummaryFields(),2) as $field) {$summaryValues[]=$summary[$field];}
    $lines=[implode('|',$summaryValues)];
    ksort($value['coins'],SORT_STRING);
    foreach ($value['coins'] as $coin=>$record) {
        $values=[$coin];
        foreach (array_slice(networkCoinFields(),1) as $field) {$values[]=$record[$field];}
        $lines[]=implode('|',$values);
    }
    return implode("\n",$lines)."\n";
}

function buildNetworkHourPayload(&$hasMore) {
    global $gateway;

    $hasMore=false;
    $entries=@scandir($gateway['networkHourDirectory']);
    if (!is_array($entries)) {return false;}
    $current=networkHourKey((int)(floor(time()/3600)*3600));
    $files=[];
    foreach ($entries as $entry) {
        if (preg_match('/^([0-9]{8}T[0-9]{2}0000Z)\\.json$/',$entry,$matches) && $matches[1]<$current) {$files[]=$entry;}
    }
    sort($files,SORT_STRING);
    if (count($files)===0) {return ['empty'=>true];}
    $hasMore=count($files)>1;
    $path=$gateway['networkHourDirectory'].'/'.$files[0];
    $handle=@fopen($path,'rb');
    if ($handle===false || !flock($handle,LOCK_SH)) {if (is_resource($handle)) {fclose($handle);}return false;}
    $raw=stream_get_contents($handle,CC_PROXY_NETWORK_HOUR_MAX_BYTES*4);
    flock($handle,LOCK_UN);
    fclose($handle);
    $value=is_string($raw)?json_decode($raw,true):null;
    $hourStart=is_array($value) && isset($value['hourStart'])?$value['hourStart']:0;
    if (!validNetworkHourAggregate($value,$hourStart) || networkHourKey($hourStart).'.json'!==$files[0]) {return false;}
    $record=networkHourRecord($value);
    $coinCount=0;
    $hourUTC=networkHourKey($hourStart);
    if (!validateNetworkHourRecord($record,$hourUTC,$coinCount)) {return false;}
    return ['empty'=>false,'path'=>$path,'payload'=>['operation'=>'networkHour','protocol'=>2,'bootstrapId'=>$gateway['bootstrapId'],'proxyId'=>$gateway['proxyId'],'proxyUrl'=>$gateway['publicUrl'],'sentAt'=>time(),'hourUTC'=>$hourUTC,'digest'=>hash('sha256',$record),'record'=>$record]];
}

function finishNetworkHour() {
    global $gateway;

    if ($gateway['operatorConfigurationError']!=='' || !is_string($gateway['networkHour']) || !is_dir($gateway['networkHourDirectory']) || !is_readable($gateway['networkHourDirectory'])) {return;}
    $handle=@fopen($gateway['networkHour'],'c+');
    if ($handle===false || !flock($handle,LOCK_EX|LOCK_NB)) {if (is_resource($handle)) {fclose($handle);}return;}
    @chmod($gateway['networkHour'],0600);
    $watch=readNetworkHourWatch($handle);
    $now=time();
    if ($now<$watch['nextAttemptAt']) {flock($handle,LOCK_UN);fclose($handle);return;}
    $hasMore=false;
    $batch=buildNetworkHourPayload($hasMore);
    if ($batch===false) {$watch['nextAttemptAt']=$now+300;writeNetworkHourWatch($handle,$watch);flock($handle,LOCK_UN);fclose($handle);return;}
    if ($batch['empty']) {
        $watch['nextAttemptAt']=(int)(floor($now/3600)*3600+3600);
        writeNetworkHourWatch($handle,$watch);
        flock($handle,LOCK_UN);
        fclose($handle);
        return;
    }
    releaseClientResponse();
    $payload=$batch['payload'];
    $error='';
    if ($gateway['proxyId']===$gateway['bootstrapId']) {
        $response=storeNetworkHourPayload($payload,$error);
    } else {
        $traffic=[];
        $response=postJsonDocument($gateway['bootstrapUrl'],$payload,$error,2,$traffic);
        recordCentralTraffic($traffic,is_array($response) && isset($response['ok']) && $response['ok']===true);
    }
    if (is_array($response) && isset($response['ok'],$response['digest']) && $response['ok']===true && is_string($response['digest']) && hash_equals($payload['digest'],$response['digest'])) {
        @unlink($batch['path']);
        $watch['lastSuccessAt']=$now;
        $watch['nextAttemptAt']=$hasMore?$now+1:(int)(floor($now/3600)*3600+3600);
    } else {
        $watch['nextAttemptAt']=$now+300;
    }
    writeNetworkHourWatch($handle,$watch);
    flock($handle,LOCK_UN);
    fclose($handle);
}

function normalizedOrigin($value) {
    if (!is_string($value) || $value==='') {return false;}
    $parts=parse_url($value);
    if (!is_array($parts) || !isset($parts['scheme'],$parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['path']) && $parts['path']!=='') {return false;}
    $scheme=strtolower($parts['scheme']);
    if ($scheme!=='http' && $scheme!=='https') {return false;}
    $origin=$scheme.'://'.strtolower($parts['host']);
    if (isset($parts['port']) && !(($scheme==='https' && $parts['port']===443) || ($scheme==='http' && $parts['port']===80))) {$origin.=':'.$parts['port'];}
    return $origin;
}

function directoryOriginAllowed($origin) {
    global $gateway;

    $error='';
    $directory=readProxyDirectory($gateway['proxyDirectoryFile'],null,$error);
    if ($directory===false) {return false;}
    foreach ($directory['proxies'] as $url=>$entry) {
        if ($entry['status']!=='OK') {continue;}
        $candidate=normalizedOrigin(substr($url,0,-strlen('/proxy.php')));
        if ($candidate!==false && hash_equals($candidate,$origin)) {return true;}
    }
    return false;
}

function browserRequestContext() {
    global $gateway;

    $fetchSite=isset($_SERVER['HTTP_SEC_FETCH_SITE'])?strtolower((string)$_SERVER['HTTP_SEC_FETCH_SITE']):'';
    if (!isset($_SERVER['HTTP_ORIGIN']) || $_SERVER['HTTP_ORIGIN']==='') {
        return $fetchSite==='cross-site'?false:['external'=>false,'origin'=>false];
    }
    $origin=normalizedOrigin($_SERVER['HTTP_ORIGIN']);
    $expected=$gateway['origin'];
    if ($origin===false || $expected===false) {return false;}
    if (hash_equals($expected,$origin)) {return ['external'=>false,'origin'=>$origin];}
    if (!directoryOriginAllowed($origin)) {return false;}
    return ['external'=>true,'origin'=>$origin];
}

function corsPreflightAllowed() {
    $method=isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'])?strtoupper(trim((string)$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'])):'';
    if ($method!=='POST') {return false;}
    $requested=isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'])?trim((string)$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']):'';
    if ($requested==='') {return true;}
    foreach (explode(',',$requested) as $header) {
        if (strtolower(trim($header))!=='content-type') {return false;}
    }
    return true;
}

function sendCorsHeaders(array $context,$preflight=false) {
    if (empty($context['external']) || !isset($context['origin']) || !is_string($context['origin']) || headers_sent()) {return;}
    header('Access-Control-Allow-Origin: '.$context['origin']);
    header('Vary: Origin');
    if ($preflight) {
        header('Access-Control-Allow-Methods: POST');
        header('Access-Control-Allow-Headers: Content-Type');
        header('Access-Control-Max-Age: 600');
    }
}

function sendJson(array $body,$status=200) {
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    }
    $json=json_encode($body,JSON_UNESCAPED_SLASHES);
    if ($json===false) {
        $json='{"ok":false,"error":"JSON_ENCODE_FAILED"}';
    }
    writeNetworkLog($json,$status);
    echo $json;
}

function writeSocketRequest($socket,$request,&$bytesWritten,$deadline=null) {
    $bytesWritten=0;
    $offset=0;
    $length=strlen($request);
    while ($offset<$length) {
        if ($deadline!==null) {
            $remaining=$deadline-microtime(true);
            if ($remaining<=0) {return false;}
            setSocketTimeRemaining($socket,$remaining);
        }
        $written=@fwrite($socket,substr($request,$offset));
        if ($written===false || $written===0) {
            return false;
        }
        $offset+=$written;
        $bytesWritten+=$written;
    }
    return true;
}

function setRequestBudget($operation) {
    global $requestDeadline;

    $seconds=7;
    if ($operation==='history') {$seconds=40;}
    elseif ($operation==='broadcast' || $operation==='transactionStatus' || $operation==='zeroConfirmation') {$seconds=20;}
    elseif ($operation==='rotRegister' || $operation==='rotRegistrationStatus') {$seconds=15;}
    elseif ($operation==='proxyPing' || $operation==='proxyInfo' || $operation==='proxyDirectory' || $operation==='proxyHello') {$seconds=5;}
    $requestDeadline=microtime(true)+$seconds;
}

function remainingRequestTime() {
    global $requestDeadline;

    if (!is_float($requestDeadline) && !is_int($requestDeadline)) {return 60.0;}
    return max(0.0,$requestDeadline-microtime(true));
}

function setSocketTimeRemaining($socket,$seconds) {
    $seconds=max(0.001,$seconds);
    $whole=(int)floor($seconds);
    $microseconds=(int)floor(($seconds-$whole)*1000000);
    return stream_set_timeout($socket,$whole,$microseconds);
}

function rotIdentity(array $rot) {
    return [
        'rotId'=>isset($rot['rotId'])?$rot['rotId']:null,
        'rotCoin'=>isset($rot['coin'])?$rot['coin']:null,
        'rotHost'=>isset($rot['host'])?$rot['host']:null,
        'rotPort'=>isset($rot['port'])?$rot['port']:null,
        'rotProtocol'=>isset($rot['protocol'])?$rot['protocol']:0,
        'registrationVersion'=>isset($rot['registrationVersion'])?$rot['registrationVersion']:null,
        'rotNickname'=>isset($rot['nickname'])?$rot['nickname']:null,
        'rotStatus'=>isset($rot['status'])?$rot['status']:null,
        'statusLatencyMs'=>isset($rot['statusLatencyMs'])?$rot['statusLatencyMs']:null,
        'hadFailures'=>isset($rot['consecutiveFailures']) && (int)$rot['consecutiveFailures']>0
    ];
}

function wrapRotRequest(array $rot,$body) {
    global $gateway;

    if (!isset($rot['protocol']) || $rot['protocol']!==1) {return $body;}
    if (!isset($rot['rotId'],$rot['authToken'])) {return false;}
    $body=rtrim($body,"\r\n");
    $timestamp=time();
    $mac=hash_hmac('sha256','CCP1|REQ|'.$gateway['proxyId'].'|'.$rot['rotId'].'|'.$timestamp.'|'.$body,$rot['authToken']);
    return 'CCP1|'.$gateway['proxyId'].'|'.$rot['rotId'].'|'.$timestamp.'|'.$mac.'|'.$body."\n";
}

function unwrapRotResponse(array $rot,$raw) {
    global $gateway;

    if (!isset($rot['protocol']) || $rot['protocol']!==1) {return $raw;}
    if (!isset($rot['rotId'],$rot['authToken'])) {return false;}
    $parts=explode('|',$raw,6);
    if (count($parts)!==6 || $parts[0]!=='CCP1' || !hash_equals($gateway['proxyId'],$parts[1]) || !hash_equals($rot['rotId'],$parts[2]) || !preg_match('/^-?[0-9]+$/',$parts[3]) || !preg_match('/^[0-9a-f]{64}$/',$parts[4])) {
        return false;
    }
    $timestamp=(int)$parts[3];
    if (abs(time()-$timestamp)>$gateway['timestampTolerance']) {return false;}
    $expected=hash_hmac('sha256','CCP1|RES|'.$gateway['proxyId'].'|'.$rot['rotId'].'|'.$timestamp.'|'.$parts[5],$rot['authToken']);
    return hash_equals($expected,$parts[4])?$parts[5]:false;
}

function exchangeWithRot(array $rot,$request,$readTimeout,$maxResponseBytes) {
    global $gateway;

    $started=microtime(true);
    $requestBytes=0;
    $responseBytes=0;
    $request=wrapRotRequest($rot,$request);
    if ($request===false) {
        return array_merge(['technical'=>true,'submitted'=>false,'requestBytes'=>0,'responseBytes'=>0,'roundTripMs'=>0],rotIdentity($rot));
    }
    $remaining=remainingRequestTime();
    if ($remaining<=0) {
        return array_merge(['technical'=>true,'submitted'=>false,'skipFailure'=>true,'timedOut'=>true,'requestBytes'=>0,'responseBytes'=>0,'roundTripMs'=>0],rotIdentity($rot));
    }
    $host=strpos($rot['host'],':')===false?$rot['host']:'['.$rot['host'].']';
    $endpoint='tcp://'.$host.':'.$rot['port'];
    $absoluteDeadline=min($started+$readTimeout,microtime(true)+$remaining);
    $errorNumber=0;
    $errorMessage='';
    $socket=@stream_socket_client(
        $endpoint,
        $errorNumber,
        $errorMessage,
        min($gateway['connectTimeout'],$remaining),
        STREAM_CLIENT_CONNECT
    );
    if ($socket===false) {
        return array_merge(['technical'=>true,'submitted'=>false,'requestBytes'=>0,'responseBytes'=>0,'roundTripMs'=>(int)round((microtime(true)-$started)*1000)],rotIdentity($rot));
    }

    setSocketTimeRemaining($socket,max(0.001,$absoluteDeadline-microtime(true)));
    if (!writeSocketRequest($socket,$request,$requestBytes,$absoluteDeadline)) {
        fclose($socket);
        return array_merge(['technical'=>true,'submitted'=>$requestBytes>0,'requestBytes'=>$requestBytes,'responseBytes'=>0,'roundTripMs'=>(int)round((microtime(true)-$started)*1000)],rotIdentity($rot));
    }

    $raw='';
    while (!feof($socket)) {
        $remaining=$absoluteDeadline-microtime(true);
        if ($remaining<=0) {
            fclose($socket);
            return array_merge(['technical'=>true,'submitted'=>true,'timedOut'=>true,'requestBytes'=>$requestBytes,'responseBytes'=>$responseBytes,'roundTripMs'=>(int)round((microtime(true)-$started)*1000)],rotIdentity($rot));
        }
        setSocketTimeRemaining($socket,$remaining);
        $chunk=fread($socket,8192);
        if ($chunk===false) {
            fclose($socket);
            return array_merge(['technical'=>true,'submitted'=>true,'requestBytes'=>$requestBytes,'responseBytes'=>$responseBytes,'roundTripMs'=>(int)round((microtime(true)-$started)*1000)],rotIdentity($rot));
        }
        $raw.=$chunk;
        $responseBytes+=strlen($chunk);
        if (strlen($raw)>$maxResponseBytes) {
            fclose($socket);
            return array_merge(['technical'=>true,'submitted'=>true,'requestBytes'=>$requestBytes,'responseBytes'=>$responseBytes,'roundTripMs'=>(int)round((microtime(true)-$started)*1000)],rotIdentity($rot));
        }
        $metadata=stream_get_meta_data($socket);
        if (!empty($metadata['timed_out'])) {
            fclose($socket);
            return array_merge(['technical'=>true,'submitted'=>true,'timedOut'=>true,'requestBytes'=>$requestBytes,'responseBytes'=>$responseBytes,'roundTripMs'=>(int)round((microtime(true)-$started)*1000)],rotIdentity($rot));
        }
    }
    fclose($socket);

    $unwrapped=unwrapRotResponse($rot,trim($raw));
    if ($unwrapped===false) {
        return array_merge(['technical'=>true,'submitted'=>true,'requestBytes'=>$requestBytes,'responseBytes'=>$responseBytes,'roundTripMs'=>(int)round((microtime(true)-$started)*1000)],rotIdentity($rot));
    }
    return array_merge([
        'technical'=>false,
        'submitted'=>true,
        'decoded'=>json_decode(trim($unwrapped),true),
        'requestBytes'=>$requestBytes,
        'responseBytes'=>$responseBytes,
        'roundTripMs'=>(int)round((microtime(true)-$started)*1000)
    ],rotIdentity($rot));
}

function validateRotStatusResponse($response,$requestId,$coin) {
    if (!is_array($response) || !isset($response['ok'],$response['id'],$response['coin'],$response['ready'],$response['recovering'],$response['height'],$response['blockHash'],$response['checkpoints'])) {return false;}
    if ($response['ok']!==true || !is_string($response['id']) || !hash_equals($requestId,$response['id']) || $response['coin']!==$coin || !is_bool($response['ready']) || !is_bool($response['recovering'])) {return false;}
    if (!isNonNegativeInteger($response['height']) || !is_string($response['blockHash']) || !preg_match('/^[0-9a-f]{64}$/',$response['blockHash']) || !is_array($response['checkpoints']) || count($response['checkpoints'])<1 || count($response['checkpoints'])>8) {return false;}
    $checkpoints=[];
    foreach ($response['checkpoints'] as $height=>$hash) {
        if (!preg_match('/^[0-9]+$/',(string)$height) || (int)$height<1 || (int)$height>$response['height'] || !is_string($hash) || !preg_match('/^[0-9a-f]{64}$/',$hash)) {return false;}
        $checkpoints[(string)(int)$height]=$hash;
    }
    ksort($checkpoints,SORT_NUMERIC);
    $response['checkpoints']=$checkpoints;
    return $response;
}

function statusCheckpointHeights($coin) {
    $error='';
    $heights=readCoinRegistry($coin,function(&$registry) use ($coin) {
        if (!isset($registry['coins'][$coin]['checkpoints']) || !is_array($registry['coins'][$coin]['checkpoints'])) {return [];}
        return array_keys($registry['coins'][$coin]['checkpoints']);
    },$error);
    return is_array($heights)?array_slice($heights,-8):[];
}

function queryRegisteredRotStatus(array $record) {
    global $gateway;

    $requestId=newRequestId();
    if ($requestId===false) {return ['technical'=>true,'roundTripMs'=>0];}
    $parameters=$record['coin'];
    $heights=statusCheckpointHeights($record['coin']);
    if (count($heights)>0) {$parameters.=','.implode(',',$heights);}
    $result=exchangeWithRot($record,$requestId.'|status|'.$parameters."\n",$gateway['statusReadTimeout'],$gateway['maxTransactionResponseBytes']);
    if ($result['technical']) {return $result;}
    $validated=validateRotStatusResponse($result['decoded'],$requestId,$record['coin']);
    if ($validated===false) {$result['technical']=true;return $result;}
    $result['response']=$validated;
    return $result;
}

function checkpointVerdict(array &$registry,array $record,array $checkpoints) {
    $coin=$record['coin'];
    $coinState=isset($registry['coins'][$coin]) && is_array($registry['coins'][$coin])?$registry['coins'][$coin]:[];
    $accepted=isset($coinState['checkpoints']) && is_array($coinState['checkpoints'])?$coinState['checkpoints']:[];
    $leadingRotId=isset($coinState['leadingRotId'])?$coinState['leadingRotId']:null;
    $refreshedAt=isset($coinState['refreshedAt'])?(int)$coinState['refreshedAt']:0;
    if (count($accepted)===0) {
        if (empty($record['trustedSeed'])) {return 'CANDIDATE';}
        $registry['coins'][$coin]=['leadingRotId'=>$record['rotId'],'checkpoints'=>$checkpoints,'refreshedAt'=>time()];
        return 'LEADING';
    }

    $operators=[];
    foreach ($registry['rots'] as $other) {
        $acceptedStatus=is_array($other) && isset($other['status']) && in_array($other['status'],['LEADING','READY'],true);
        $trustedEvidence=is_array($other) && !empty($other['trustedSeed']) && isset($other['status']) && in_array($other['status'],['CANDIDATE','RECOVERING','QUARANTINED'],true);
        if (!is_array($other) || !isset($other['coin'],$other['rotId'],$other['host'],$other['checkpoints']) || $other['coin']!==$coin || $other['rotId']===$record['rotId'] || (!$acceptedStatus && !$trustedEvidence)) {continue;}
        $host=$other['host'];
        $currentStatusAt=isset($operators[$host]['lastStatusAt'])?(int)$operators[$host]['lastStatusAt']:0;
        if (!isset($operators[$host]) || (isset($other['lastStatusAt']) && $other['lastStatusAt']>$currentStatusAt)) {
            $operators[$host]=$other;
        }
    }
    $operators[$record['host']]=array_merge($record,['checkpoints'=>$checkpoints]);
    $compared=0;
    $mismatch=false;

    foreach ($accepted as $height=>$acceptedHash) {
        if (!isset($checkpoints[$height])) {continue;}
        $votes=[];
        foreach ($operators as $operator) {
            if (!isset($operator['checkpoints'][$height])) {continue;}
            $hash=$operator['checkpoints'][$height];
            $votes[$hash]=isset($votes[$hash])?$votes[$hash]+1:1;
        }
        $referenceHash=$acceptedHash;
        $total=array_sum($votes);
        if ($total>=3) {
            arsort($votes,SORT_NUMERIC);
            $majorityHash=(string)key($votes);
            if ((int)current($votes)>intdiv($total,2)) {$referenceHash=$majorityHash;$accepted[$height]=$majorityHash;}
        }
        $compared++;
        if (!hash_equals($referenceHash,$checkpoints[$height])) {$mismatch=true;}
    }
    if (!$mismatch && $refreshedAt+86400<=time()) {
        foreach ($checkpoints as $height=>$hash) {
            if (isset($accepted[$height])) {continue;}
            $votes=[];
            foreach ($operators as $operator) {
                if (!isset($operator['checkpoints'][$height])) {continue;}
                $operatorHash=$operator['checkpoints'][$height];
                $votes[$operatorHash]=isset($votes[$operatorHash])?$votes[$operatorHash]+1:1;
            }
            arsort($votes,SORT_NUMERIC);
            $topVotes=count($votes)>0?(int)current($votes):0;
            $total=array_sum($votes);
            $oneTrusted=$total===1 && $leadingRotId===$record['rotId'] && !empty($record['trustedSeed']);
            $twoAgree=$total===2 && $topVotes===2;
            $majority=$total>=3 && $topVotes>intdiv($total,2);
            if ($oneTrusted || $twoAgree || $majority) {$accepted[$height]=(string)key($votes);}
        }
        ksort($accepted,SORT_NUMERIC);
        $registry['coins'][$coin]['checkpoints']=array_slice($accepted,-8,null,true);
        $registry['coins'][$coin]['refreshedAt']=time();
    }
    if ($mismatch) {return 'QUARANTINED';}
    if ($compared===0) {return 'CANDIDATE';}
    if ($leadingRotId===$record['rotId']) {return 'LEADING';}
    $leaderActive=false;
    foreach ($registry['rots'] as $other) {
        if (is_array($other) && isset($other['rotId'],$other['status']) && $other['rotId']===$leadingRotId && !in_array($other['status'],['ENDED','QUARANTINED'],true)) {$leaderActive=true;break;}
    }
    if (!$leaderActive) {
        $registry['coins'][$coin]['leadingRotId']=$record['rotId'];
        return 'LEADING';
    }
    return 'READY';
}

function statusHeightReference(array $registry,array $record,$height) {
    global $gateway,$coinConfiguration;

    $coin=$record['coin'];
    $operators=[];
    foreach ($registry['rots'] as $other) {
        $acceptedStatus=is_array($other) && isset($other['status']) && in_array($other['status'],['LEADING','READY'],true);
        $trustedEvidence=is_array($other) && !empty($other['trustedSeed']) && isset($other['status']) && in_array($other['status'],['CANDIDATE','RECOVERING','QUARANTINED'],true);
        if (!is_array($other) || !isset($other['coin'],$other['host'],$other['lastHeight']) || $other['coin']!==$coin || (!$acceptedStatus && !$trustedEvidence)) {continue;}
        $operators[$other['host']]=['rotId'=>$other['rotId'],'height'=>(int)$other['lastHeight']];
    }
    $operators[$record['host']]=['rotId'=>$record['rotId'],'height'=>$height];
    $values=array_values($operators);
    if (count($values)<=1) {return $height;}
    if (count($values)===2) {
        $leader=isset($registry['coins'][$coin]['leadingRotId'])?$registry['coins'][$coin]['leadingRotId']:null;
        foreach ($values as $value) {if ($value['rotId']===$leader) {return $value['height'];}}
        return max($values[0]['height'],$values[1]['height']);
    }
    $heights=array_map(function($value) {return $value['height'];},$values);
    sort($heights,SORT_NUMERIC);
    return $heights[(int)floor(count($heights)/2)];
}

function statusHeightAcceptable($coin,$height,$reference) {
    global $gateway;

    return $height+$gateway['maxHeightLag']>=$reference;
}

function rotResponseHeightAcceptable(array $rot,$height) {
    if (!isset($rot['protocol']) || $rot['protocol']!==1) {return true;}
    if (!is_int($height) || $height<0) {return false;}
    $reference=isset($rot['heightReference'])?(int)$rot['heightReference']:(isset($rot['lastHeight'])?(int)$rot['lastHeight']:$height);
    return statusHeightAcceptable($rot['coin'],$height,$reference);
}

function completeProbeTrust(array &$registry,array $record,array $response) {
    global $gateway;

    $now=isset($record['lastStatusAt'])?(int)$record['lastStatusAt']:time();
    $verdict=checkpointVerdict($registry,$record,$response['checkpoints']);
    $record['heightReference']=statusHeightReference($registry,$record,$response['height']);
    if (($verdict==='READY' || $verdict==='LEADING') && !statusHeightAcceptable($record['coin'],$response['height'],$record['heightReference'])) {$verdict='RECOVERING';$record['statusReason']='CHAIN_HEIGHT_LAG';}
    if ($verdict==='QUARANTINED') {
        $record['checkpointFailures']=isset($record['checkpointFailures'])?(int)$record['checkpointFailures']+1:1;
        if ($record['checkpointFailures']>=3) {
            $verdict='ENDED';
            $record['endedAt']=$now;
            $record['endedReason']='REPEATED_CHECKPOINT_MISMATCH';
        }
    } elseif ($verdict==='LEADING' || $verdict==='READY') {
        $record['checkpointFailures']=0;
    }
    $record['status']=$verdict;
    if ($verdict==='LEADING' || $verdict==='READY') {$record['statusReason']='';}
    elseif ($verdict==='QUARANTINED') {$record['statusReason']='CHECKPOINT_DISAGREEMENT';}
    elseif ($verdict==='ENDED' && !isset($record['statusReason'])) {$record['statusReason']='REPEATED_CHECKPOINT_MISMATCH';}
    $record['readyUntil']=in_array($verdict,['LEADING','READY'],true)?$now+$gateway['statusFreshness']:0;
    $record['retryAt']=$verdict==='QUARANTINED'?$now+$gateway['quarantineSeconds']:($verdict==='CANDIDATE'?$now+300:($verdict==='RECOVERING'?$now+60:0));
    return $record;
}

function probeRegisteredRot(array $record) {
    $result=queryRegisteredRotStatus($record);
    $now=time();
    $record['lastStatusAt']=$now;
    if (!isset($result['technical']) || $result['technical']) {
        $record['status']='RECOVERING';
        $record['statusReason']='STATUS_PROBE_FAILED';
        $record['readyUntil']=0;
        $record['retryAt']=$now+60;
        return $record;
    }
    $sample=$result['roundTripMs'];
    $old=isset($record['statusLatencyMs']) && is_numeric($record['statusLatencyMs'])?(float)$record['statusLatencyMs']:null;
    $record['statusLatencyMs']=$old===null?(int)$sample:(int)round($old*0.8+$sample*0.2);
    $record['statusSamples']=isset($record['statusSamples'])?(int)$record['statusSamples']+1:1;
    $record['consecutiveFailures']=0;
    $record['backoffUntil']=0;
    $response=$result['response'];
    $record['lastHeight']=$response['height'];
    $record['lastBlockHash']=$response['blockHash'];
    $record['checkpoints']=$response['checkpoints'];
    if (!$response['ready'] || $response['recovering']) {
        $record['status']='RECOVERING';
        $record['statusReason']='ROT_REPORTS_RECOVERING';
        $record['readyUntil']=0;
        $record['retryAt']=$now+60;
        return $record;
    }
    $record['_trustResponse']=$response;
    return $record;
}

function newRequestId() {
    try {
        return bin2hex(random_bytes(16));
    } catch (Exception $exception) {
        return false;
    }
}

function isNonNegativeInteger($value) {
    return is_int($value) && $value>=0;
}

function decodeBase58Check($base58) {
    $alphabet='123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
    $bytes=[0];
    $length=strlen($base58);
    if ($length<26 || $length>50) {
        return false;
    }
    for ($charIndex=0;$charIndex<$length;$charIndex++) {
        $position=strpos($alphabet,$base58[$charIndex]);
        if ($position===false) {
            return false;
        }
        $carry=$position;
        $byteCount=count($bytes);
        for ($byteIndex=0;$byteIndex<$byteCount;$byteIndex++) {
            $carry+=$bytes[$byteIndex]*58;
            $bytes[$byteIndex]=$carry&0xff;
            $carry>>=8;
        }
        while ($carry>0) {
            $bytes[]=$carry&0xff;
            $carry>>=8;
        }
    }
    $binary='';
    for ($byteIndex=count($bytes)-1;$byteIndex>=0;$byteIndex--) {
        $binary.=chr($bytes[$byteIndex]);
    }
    $padding=0;
    while ($padding<$length && $base58[$padding]==='1') {
        $padding++;
    }
    $binary=str_repeat("\x00",$padding).$binary;
    if (strlen($binary)<5) {
        return false;
    }
    $payload=substr($binary,0,-4);
    $checksum=substr($binary,-4);
    $expected=substr(hash('sha256',hash('sha256',$payload,true),true),0,4);
    if (!hash_equals($expected,$checksum)) {
        return false;
    }
    return $payload;
}

function bech32Polymod(array $values) {
    $generators=[0x3b6a57b2,0x26508e6d,0x1ea119fa,0x3d4233dd,0x2a1462b3];
    $checksum=1;
    foreach ($values as $value) {
        if (!is_int($value) || $value<0 || $value>31) {return false;}
        $top=$checksum>>25;
        $checksum=(($checksum&0x1ffffff)<<5)^$value;
        for ($index=0;$index<5;$index++) {
            if ((($top>>$index)&1)===1) {$checksum^=$generators[$index];}
        }
    }
    return $checksum;
}

function decodeBech32P2wpkh($address,$expectedHrp) {
    if (!is_string($address) || !is_string($expectedHrp) || $expectedHrp==='' || strlen($address)>90 || strlen($address)<14) {return false;}
    if (preg_match('/[a-z]/',$address) && preg_match('/[A-Z]/',$address)) {return false;}
    $normalized=strtolower($address);
    $separator=strrpos($normalized,'1');
    if ($separator===false || $separator<1 || $separator+7>strlen($normalized)) {return false;}
    $hrp=substr($normalized,0,$separator);
    if ($hrp!==$expectedHrp) {return false;}
    $charset='qpzry9x8gf2tvdw0s3jn54khce6mua7l';
    $words=[];
    $encoded=substr($normalized,$separator+1);
    for ($index=0;$index<strlen($encoded);$index++) {
        $value=strpos($charset,$encoded[$index]);
        if ($value===false) {return false;}
        $words[]=$value;
    }
    $checksumValues=[];
    for ($index=0;$index<strlen($hrp);$index++) {$checksumValues[]=ord($hrp[$index])>>5;}
    $checksumValues[]=0;
    for ($index=0;$index<strlen($hrp);$index++) {$checksumValues[]=ord($hrp[$index])&31;}
    if (bech32Polymod(array_merge($checksumValues,$words))!==1) {return false;}
    $payload=array_slice($words,0,-6);
    if (count($payload)<2 || $payload[0]!==0) {return false;}
    $accumulator=0;
    $bits=0;
    $program='';
    foreach (array_slice($payload,1) as $value) {
        $accumulator=(($accumulator<<5)|$value)&4095;
        $bits+=5;
        while ($bits>=8) {
            $bits-=8;
            $program.=chr(($accumulator>>$bits)&255);
        }
    }
    if ($bits>=5 || (($accumulator<<(8-$bits))&255)!==0 || strlen($program)!==20) {return false;}
    return $program;
}

function validRecipientAddress($address) {
    global $gateway;

    if (!is_string($address) || $address==='') {return false;}
    $payload=decodeBase58Check($address);
    if ($payload!==false && strlen($payload)===21 && ord($payload[0])===$gateway['versionByte']) {return true;}
    return $gateway['bech32Hrp']!==null && decodeBech32P2wpkh($address,$gateway['bech32Hrp'])!==false;
}

function validateAddresses($input,&$error) {
    global $gateway;

    if (!isset($input['addresses']) || !is_array($input['addresses'])) {
        $error='INVALID_ADDRESS_SET';
        return false;
    }
    $count=count($input['addresses']);
    if ($count<1 || $count>$gateway['maxAddresses']) {
        $error='INVALID_ADDRESS_COUNT';
        return false;
    }
    $addresses=[];
    $seen=[];
    foreach ($input['addresses'] as $address) {
        if (!is_string($address) || $address==='' || isset($seen[$address])) {
            $error='INVALID_ADDRESS_SET';
            return false;
        }
        $payload=decodeBase58Check($address);
        if ($payload===false || strlen($payload)!==21 || ord($payload[0])!==$gateway['versionByte']) {
            $error='INVALID_'.$gateway['coin'].'_ADDRESS';
            return false;
        }
        $seen[$address]=true;
        $addresses[]=$address;
    }
    return $addresses;
}

function validateKnownState($input,array $addresses,&$error) {
    $hasHeight=array_key_exists('height',$input);
    $hasChanges=array_key_exists('lastChangeHeights',$input);
    if (!$hasHeight && !$hasChanges) {
        return null;
    }
    if (!$hasHeight || !$hasChanges || !is_int($input['height']) || $input['height']<0 || !is_array($input['lastChangeHeights']) || count($input['lastChangeHeights'])!==count($addresses)) {
        $error='INVALID_KNOWN_STATE';
        return false;
    }
    $changes=[];
    foreach ($input['lastChangeHeights'] as $changeHeight) {
        if ($changeHeight===null) {
            $changes[]=null;
        } elseif (!is_int($changeHeight) || $changeHeight<0 || $changeHeight>$input['height']) {
            $error='INVALID_CHANGE_HEIGHTS';
            return false;
        } else {
            $changes[]=$changeHeight;
        }
    }
    return ['height'=>$input['height'],'changes'=>$changes];
}

function buildPubsParameters(array $addresses,$knownState) {
    $addressList=implode(',',$addresses);
    if (!is_array($knownState)) {
        return $addressList;
    }
    $markers=[];
    foreach ($knownState['changes'] as $changeHeight) {
        $markers[]=$changeHeight===null?'-':(string)$changeHeight;
    }
    return $knownState['height'].';'.$addressList.';'.implode(',',$markers);
}

function validateRotAddressState($addressState,$expectedAddress,$height,&$addressBalance,&$outpoints) {
    if (!is_array($addressState) || !isset($addressState['address']) || $addressState['address']!==$expectedAddress) {
        return false;
    }
    if (!array_key_exists('lastChangeHeight',$addressState) || ($addressState['lastChangeHeight']!==null && (!isNonNegativeInteger($addressState['lastChangeHeight']) || $addressState['lastChangeHeight']>$height))) {
        return false;
    }
    if (!isset($addressState['balance']) || !isNonNegativeInteger($addressState['balance']) || !isset($addressState['utxos']) || !is_array($addressState['utxos'])) {
        return false;
    }
    $addressBalance=0;
    foreach ($addressState['utxos'] as $utxo) {
        if (!is_array($utxo) || !isset($utxo['txid']) || !is_string($utxo['txid']) || !preg_match('/^[0-9a-f]{64}$/',$utxo['txid'])) {
            return false;
        }
        if (!isset($utxo['vout']) || !isNonNegativeInteger($utxo['vout']) || !isset($utxo['value']) || !is_int($utxo['value']) || $utxo['value']<=0) {
            return false;
        }
        if (!isset($utxo['height']) || !is_int($utxo['height']) || $utxo['height']<1 || $utxo['height']>$height) {
            return false;
        }
        if (!isset($utxo['confirmations']) || !is_int($utxo['confirmations']) || $utxo['confirmations']!==$height-$utxo['height']+1) {
            return false;
        }
        if (!isset($utxo['scriptPubKey']) || !is_string($utxo['scriptPubKey']) || !preg_match('/^76a914[0-9a-f]{40}88ac$/',$utxo['scriptPubKey'])) {
            return false;
        }
        $outpoint=$utxo['txid'].':'.$utxo['vout'];
        if (isset($outpoints[$outpoint])) {return false;}
        $outpoints[$outpoint]=true;
        $addressBalance+=$utxo['value'];
        if (!is_int($addressBalance) || $addressBalance<0) {
            return false;
        }
    }
    return $addressBalance===$addressState['balance'];
}

function validateRotState(array $response,$requestId,array $addresses,$knownState) {
    global $gateway;

    if (!isset($response['id']) || !hash_equals($requestId,(string)$response['id']) || !isset($response['coin']) || $response['coin']!==$gateway['coin']) {
        return false;
    }
    if (!isset($response['height']) || !isNonNegativeInteger($response['height']) || !isset($response['blockHash']) || !is_string($response['blockHash']) || !preg_match('/^[0-9a-f]{64}$/',$response['blockHash'])) {
        return false;
    }
    if (!isset($response['addresses']) || !is_array($response['addresses'])) {
        return false;
    }
    $expectedMode=is_array($knownState)?'delta':'full';
    $mode=isset($response['mode'])?$response['mode']:'full';
    if ($mode!==$expectedMode || ($mode==='delta' && $response['height']<$knownState['height'])) {
        return false;
    }
    if ($mode==='full' && (!isset($response['balance']) || !isNonNegativeInteger($response['balance']) || count($response['addresses'])!==count($addresses))) {
        return false;
    }
    $totalBalance=0;
    $seen=[];
    $outpoints=[];
    foreach ($response['addresses'] as $position=>$addressState) {
        if (!is_array($addressState) || !isset($addressState['address'])) {
            return false;
        }
        $addressPosition=array_search($addressState['address'],$addresses,true);
        if ($addressPosition===false || isset($seen[$addressState['address']]) || ($mode==='full' && $addressPosition!==$position)) {
            return false;
        }
        $addressBalance=0;
        if (!validateRotAddressState($addressState,$addresses[$addressPosition],$response['height'],$addressBalance,$outpoints)) {
            return false;
        }
        if ($mode==='delta' && $addressState['lastChangeHeight']===$knownState['changes'][$addressPosition]) {
            return false;
        }
        $seen[$addressState['address']]=true;
        $totalBalance+=$addressBalance;
    }
    return $mode==='delta' || $totalBalance===$response['balance'];
}

function projectStateResponse(array $response) {
    if (!isset($response['ok']) || $response['ok']!==true) {
        return [
            'ok'=>false,
            'id'=>isset($response['id'])?$response['id']:null,
            'error'=>isset($response['error']) && is_string($response['error'])?substr($response['error'],0,256):'STATE_REJECTED'
        ];
    }
    $addresses=[];
    foreach ($response['addresses'] as $addressState) {
        $utxos=[];
        foreach ($addressState['utxos'] as $utxo) {
            $utxos[]=[
                'txid'=>$utxo['txid'],
                'vout'=>$utxo['vout'],
                'value'=>$utxo['value'],
                'height'=>$utxo['height'],
                'confirmations'=>$utxo['confirmations'],
                'scriptPubKey'=>$utxo['scriptPubKey']
            ];
        }
        $addresses[]=[
            'address'=>$addressState['address'],
            'lastChangeHeight'=>$addressState['lastChangeHeight'],
            'balance'=>$addressState['balance'],
            'utxos'=>$utxos
        ];
    }
    $projected=[
        'ok'=>true,
        'id'=>$response['id'],
        'coin'=>$response['coin'],
        'mode'=>isset($response['mode'])?$response['mode']:'full',
        'height'=>$response['height'],
        'blockHash'=>$response['blockHash'],
        'addresses'=>$addresses
    ];
    if (array_key_exists('balance',$response)) {$projected['balance']=$response['balance'];}
    return $projected;
}

function queryStateRot(array $rot,$requestId,array $addresses,$knownState) {
    global $gateway;

    $request=$requestId.'|pubs|'.buildPubsParameters($addresses,$knownState)."\n";
    $result=exchangeWithRot($rot,$request,$gateway['stateReadTimeout'],$gateway['maxStateResponseBytes']);
    if ($result['technical']) {
        return $result;
    }
    $decoded=$result['decoded'];
    if (!is_array($decoded) || !array_key_exists('ok',$decoded) || !isset($decoded['id']) || !hash_equals($requestId,(string)$decoded['id'])) {
        $result['technical']=true;
        $result['failureKind']='PROTOCOL';
        return $result;
    }
    if ($decoded['ok']===false) {
        $integrityErrors=['CORRUPT_TXO_INDEX','DUPLICATE_OUTPOINT'];
        if (isset($decoded['error']) && in_array($decoded['error'],$integrityErrors,true)) {
            $result['technical']=true;
            $result['failureKind']='ROT_INTEGRITY';
            return $result;
        }
        if (is_array($knownState)) {
            $result['technical']=true;
            $result['penalizeRot']=false;
            $result['failureKind']='REQUEST_DELTA';
            return $result;
        }
    }
    if ($decoded['ok']===true && !validateRotState($decoded,$requestId,$addresses,$knownState)) {
        $result['technical']=true;
        $result['failureKind']='PROTOCOL';
        return $result;
    }
    if ($decoded['ok']===true && !rotResponseHeightAcceptable($rot,$decoded['height'])) {
        $result['technical']=true;
        $result['failureKind']='STALE_HEIGHT';
        return $result;
    }
    $result['response']=$decoded;
    return $result;
}
function validateRotHistory(array $response,$requestId,array $addresses) {
    global $gateway;

    if (!isset($response['ok']) || $response['ok']!==true || !isset($response['id']) || !hash_equals($requestId,(string)$response['id']) || !isset($response['coin']) || $response['coin']!==$gateway['coin']) {
        return false;
    }
    if (!isset($response['height']) || !isNonNegativeInteger($response['height']) || !isset($response['blockHash']) || !is_string($response['blockHash']) || !preg_match('/^[0-9a-f]{64}$/',$response['blockHash'])) {
        return false;
    }
    if (!isset($response['events']) || !is_array($response['events']) || count($response['events'])>2000) {
        return false;
    }
    $seen=[];
    $lastHeight=0;
    foreach ($response['events'] as $event) {
        if (!is_array($event) || !isset($event['direction']) || !in_array($event['direction'],['IN','OUT'],true)) {return false;}
        if (!isset($event['txid']) || !is_string($event['txid']) || !preg_match('/^[0-9a-f]{64}$/',$event['txid'])) {return false;}
        if (!isset($event['vout']) || !isNonNegativeInteger($event['vout']) || !isset($event['value']) || !is_int($event['value']) || $event['value']<=0) {return false;}
        if (!isset($event['address']) || !is_string($event['address'])) {return false;}
        if (!validRecipientAddress($event['address'])) {return false;}
        $walletAddress=in_array($event['address'],$addresses,true);
        if (($event['direction']==='IN' && !$walletAddress) || ($event['direction']==='OUT' && $walletAddress)) {return false;}
        if (!isset($event['height']) || !is_int($event['height']) || $event['height']<1 || $event['height']>$response['height'] || $event['height']<$lastHeight) {return false;}
        if (!isset($event['timestamp']) || !is_int($event['timestamp']) || $event['timestamp']<1) {return false;}
        $key=$event['txid'].':'.$event['vout'];
        if (isset($seen[$key])) {return false;}
        $seen[$key]=true;
        $lastHeight=$event['height'];
    }
    return true;
}

function projectHistoryResponse(array $response) {
    $events=[];
    foreach ($response['events'] as $event) {
        $events[]=[
            'direction'=>$event['direction'],
            'txid'=>$event['txid'],
            'vout'=>$event['vout'],
            'value'=>$event['value'],
            'address'=>$event['address'],
            'height'=>$event['height'],
            'timestamp'=>$event['timestamp']
        ];
    }
    return [
        'ok'=>true,
        'id'=>$response['id'],
        'coin'=>$response['coin'],
        'height'=>$response['height'],
        'blockHash'=>$response['blockHash'],
        'events'=>$events
    ];
}
function queryHistoryRot(array $rot,$requestId,array $addresses) {
    global $gateway;

    $request=$requestId.'|history|'.implode(',',$addresses)."\n";
    $result=exchangeWithRot($rot,$request,$gateway['historyReadTimeout'],$gateway['maxHistoryResponseBytes']);
    if ($result['technical']) {return $result;}
    $decoded=$result['decoded'];
    if (!is_array($decoded) || !validateRotHistory($decoded,$requestId,$addresses)) {
        $result['technical']=true;
        $result['failureKind']='PROTOCOL';
        return $result;
    }
    if (!rotResponseHeightAcceptable($rot,$decoded['height'])) {
        $result['technical']=true;
        $result['failureKind']='STALE_HEIGHT';
        return $result;
    }
    $result['response']=$decoded;
    return $result;
}

function transactionIdFromRaw($rawHex) {
    $binary=hex2bin($rawHex);
    if ($binary===false) {
        return false;
    }
    return bin2hex(strrev(hash('sha256',hash('sha256',$binary,true),true)));
}

function validateTransactionRequest(array $input,$operation,&$error) {
    global $gateway;

    if (!isset($input['txid']) || !is_string($input['txid']) || !preg_match('/^[0-9a-fA-F]{64}$/',$input['txid'])) {
        $error='INVALID_TRANSACTION_ID';
        return false;
    }
    $txid=strtolower($input['txid']);
    if ($operation==='transactionStatus') {
        return ['command'=>'txstatus','parameter'=>$txid,'txid'=>$txid];
    }
    if ($operation==='zeroConfirmation') {
        if (!isset($input['address']) || !is_string($input['address']) || !isset($input['amountSats']) || !is_int($input['amountSats']) || $input['amountSats']<=0) {
            $error='INVALID_PAYMENT_RECEIPT';
            return false;
        }
        if (!validRecipientAddress($input['address'])) {
            $error='INVALID_PAYMENT_RECEIPT';
            return false;
        }
        return ['command'=>'zeroconf','parameter'=>$txid.','.$input['address'].','.$input['amountSats'],'txid'=>$txid,'address'=>$input['address'],'amountSats'=>$input['amountSats']];
    }
    if (!array_key_exists('rawTransaction',$input)) {
        $error='INVALID_RAW_TRANSACTION';
        return false;
    }
    $rawHex=$input['rawTransaction'];
    if (!is_string($rawHex) || strlen($rawHex)<20 || strlen($rawHex)>$gateway['maxRawTransactionHex'] || (strlen($rawHex)%2)!==0 || !ctype_xdigit($rawHex)) {
        $error='INVALID_RAW_TRANSACTION';
        return false;
    }
    $rawHex=strtolower($rawHex);
    $calculatedTxid=transactionIdFromRaw($rawHex);
    if ($calculatedTxid===false || !hash_equals($txid,$calculatedTxid)) {
        $error='TRANSACTION_ID_MISMATCH';
        return false;
    }
    return ['command'=>'send','parameter'=>$rawHex,'txid'=>$txid];
}

function validateRotTransactionResponse(array $response,$requestId,array $request) {
    global $gateway;

    if (!isset($response['id']) || !is_string($response['id']) || !hash_equals($requestId,$response['id']) || !isset($response['coin']) || $response['coin']!==$gateway['coin']) {
        return false;
    }
    if (!isset($response['technical']) || !is_bool($response['technical']) || !isset($response['status']) || !is_string($response['status'])) {
        return false;
    }
    if (isset($response['txid']) && $response['txid']!==null) {
        if (!is_string($response['txid']) || !hash_equals($request['txid'],strtolower($response['txid']))) {
            return false;
        }
    }
    if ($response['technical']) {
        return true;
    }
    if (!isset($response['ok']) || !is_bool($response['ok'])) {
        return false;
    }
    if ($request['command']==='send') {
        $allowed=['ACCEPTED','KNOWN','REJECTED'];
    } elseif ($request['command']==='zeroconf') {
        $allowed=['SEEN','NOT_SEEN','OUTPUT_MISMATCH','CONFIRMED','REJECTED'];
        if (!isset($response['address']) || $response['address']!==$request['address'] || !isset($response['amountSats']) || $response['amountSats']!==$request['amountSats']) {
            return false;
        }
    } else {
        $allowed=['MEMPOOL','CONFIRMED','UNKNOWN','REJECTED'];
    }
    return in_array($response['status'],$allowed,true);
}

function projectTransactionResponse(array $response) {
    $allowed=['ok','id','coin','technical','status','txid','accepted','error','rpcCode','rpcMessage','coreMs','rotMs','confirmed','blockHeight','confirmations','height','blockHash','address','amountSats'];
    $projected=[];
    foreach ($allowed as $field) {
        if (array_key_exists($field,$response)) {
            $value=$response[$field];
            if (($field==='error' || $field==='rpcMessage') && is_string($value)) {$value=substr($value,0,512);}
            $projected[$field]=$value;
        }
    }
    return $projected;
}

function queryTransactionRot(array $rot,$requestId,array $request) {
    global $gateway;

    $line=$requestId.'|'.$request['command'].'|'.$request['parameter']."\n";
    $result=exchangeWithRot($rot,$line,$gateway['transactionReadTimeout'],$gateway['maxTransactionResponseBytes']);
    if ($result['technical']) {
        return $result;
    }
    $decoded=$result['decoded'];
    if (!is_array($decoded) || !validateRotTransactionResponse($decoded,$requestId,$request)) {
        $result['technical']=true;
        $result['failureKind']='PROTOCOL';
        return $result;
    }
    if ($decoded['technical']) {
        $result['technical']=true;
        $result['failureKind']='ROT_TECHNICAL';
        return $result;
    }
    if (isset($decoded['height']) && !rotResponseHeightAcceptable($rot,$decoded['height'])) {
        $result['technical']=true;
        $result['failureKind']='STALE_HEIGHT';
        return $result;
    }
    $result['response']=$decoded;
    return $result;
}

function recordRotTechnicalFailure(array $result) {
    global $gateway;

    if (!isset($result['rotProtocol'],$result['rotCoin'],$result['rotId'])) {return;}
    $coin=$result['rotCoin'];
    $rotId=$result['rotId'];
    $protocol=$result['rotProtocol'];
    $registrationVersion=isset($result['registrationVersion'])?$result['registrationVersion']:null;
    $error='';
    $change=changeCoinRegistry($coin,function(&$registry) use ($coin,$rotId,$protocol,$registrationVersion,$result,$gateway) {
        $oldStatus='LEGACY_READY';
        if ($protocol===1) {
            $key=registryKey($coin,$rotId);
            if (!isset($registry['rots'][$key]) || !isset($registry['rots'][$key]['registrationVersion']) || !is_string($registrationVersion) || !hash_equals($registry['rots'][$key]['registrationVersion'],$registrationVersion)) {return false;}
            $record=&$registry['rots'][$key];
            $oldStatus=isset($record['status'])?$record['status']:'CANDIDATE';
            $failureKind=isset($result['failureKind'])?$result['failureKind']:'';
            if ($failureKind==='STALE_HEIGHT') {
                $record['status']='RECOVERING';
                $record['readyUntil']=0;
                $record['retryAt']=time()+60;
            } elseif ($failureKind==='ROT_INTEGRITY') {
                $record['status']='QUARANTINED';
                $record['readyUntil']=0;
                $record['retryAt']=time()+$gateway['quarantineSeconds'];
                $record['endedReason']='ROT_INDEX_INTEGRITY';
            }
        } else {
            if (!isset($result['rotHost'],$result['rotPort'])) {return false;}
            $key=$coin.'|'.endpointKey($result['rotHost'],$result['rotPort']);
            if (!isset($registry['legacyHealth'][$key]) || !is_array($registry['legacyHealth'][$key])) {$registry['legacyHealth'][$key]=[];}
            $record=&$registry['legacyHealth'][$key];
        }
        $now=time();
        $failures=isset($record['consecutiveFailures'])?(int)$record['consecutiveFailures']+1:1;
        if (!isset($record['lastFailureAt']) || $record['lastFailureAt']+3600<$now) {$failures=1;}
        $record['consecutiveFailures']=$failures;
        $record['lastFailureAt']=$now;
        $record['backoffUntil']=$now+min(300,5*(2**min(6,$failures-1)));
        if ($failures===1 && $protocol===1) {queueRotMessage($record,'ROT_TECHNICAL_FAILURE','Proxy could not complete a ROT request',$now);}
        $newStatus=$protocol===1 && isset($record['status'])?$record['status']:'LEGACY_BACKOFF';
        return ['first'=>$failures===1,'failures'=>$failures,'from'=>$oldStatus,'to'=>$newStatus,'reason'=>isset($result['failureKind'])?$result['failureKind']:'ROT_TECHNICAL'];
    },$error);
    if (is_array($change) && !empty($change['first'])) {
        writeHealthEvent(['kind'=>'ROT_FAILURE','coin'=>$coin,'rotId'=>$rotId,'nickname'=>isset($result['rotNickname'])?$result['rotNickname']:null,'from'=>$change['from'],'to'=>$change['to'],'reason'=>$change['reason'],'failures'=>$change['failures']]);
    }
}

function clearRotTechnicalFailure(array $result) {
    if (empty($result['hadFailures']) || !isset($result['rotProtocol'],$result['rotCoin'],$result['rotId'])) {return;}
    $coin=$result['rotCoin'];
    $rotId=$result['rotId'];
    $protocol=$result['rotProtocol'];
    $registrationVersion=isset($result['registrationVersion'])?$result['registrationVersion']:null;
    $error='';
    $change=changeCoinRegistry($coin,function(&$registry) use ($coin,$rotId,$protocol,$registrationVersion,$result) {
        if ($protocol===1) {
            $key=registryKey($coin,$rotId);
            if (!isset($registry['rots'][$key]) || !isset($registry['rots'][$key]['registrationVersion']) || !is_string($registrationVersion) || !hash_equals($registry['rots'][$key]['registrationVersion'],$registrationVersion)) {return false;}
            $record=&$registry['rots'][$key];
            $failures=isset($record['consecutiveFailures'])?(int)$record['consecutiveFailures']:0;
            $record['consecutiveFailures']=0;
            $record['backoffUntil']=0;
            unset($record['lastFailureAt']);
            if ($failures>0) {queueRotMessage($record,'ROT_RECOVERED','Proxy completed a ROT request after a technical failure',time());}
            return ['recovered'=>$failures>0,'failures'=>$failures,'status'=>isset($record['status'])?$record['status']:'READY'];
        }
        if (!isset($result['rotHost'],$result['rotPort'])) {return false;}
        $key=$coin.'|'.endpointKey($result['rotHost'],$result['rotPort']);
        $failures=isset($registry['legacyHealth'][$key]['consecutiveFailures'])?(int)$registry['legacyHealth'][$key]['consecutiveFailures']:0;
        if (isset($registry['legacyHealth'][$key])) {unset($registry['legacyHealth'][$key]);}
        return ['recovered'=>$failures>0,'failures'=>$failures,'status'=>'LEGACY_READY'];
    },$error);
    if (is_array($change) && !empty($change['recovered'])) {
        writeHealthEvent(['kind'=>'ROT_RECOVERY','coin'=>$coin,'rotId'=>$rotId,'nickname'=>isset($result['rotNickname'])?$result['rotNickname']:null,'to'=>$change['status'],'failures'=>$change['failures']]);
    }
}

function recordAttempt(array $result,$attempt) {
    global $networkEvent;

    if (!is_array($networkEvent)) {
        return;
    }
    $networkEvent['attempts']=$attempt;
    $networkEvent['rotRequestBytes']+=$result['requestBytes'];
    $networkEvent['rotResponseBytes']+=$result['responseBytes'];
    $networkEvent['rotId']=isset($result['rotId'])?$result['rotId']:null;
    $networkEvent['rotNickname']=isset($result['rotNickname'])?$result['rotNickname']:null;
    $networkEvent['rotStatus']=isset($result['rotStatus'])?$result['rotStatus']:null;
    $networkEvent['statusLatencyMs']=isset($result['statusLatencyMs'])?$result['statusLatencyMs']:null;
    $networkEvent['rotRoundTripMs']=isset($result['roundTripMs'])?$result['roundTripMs']:null;
    if (!empty($result['technical'])) {
        $networkEvent['rotErrorCount']++;
        if (!empty($result['timedOut'])) {$networkEvent['rotTimeoutCount']++;}
    } else {
        $networkEvent['rotOkCount']++;
    }
    if (!empty($result['technical']) && empty($result['skipFailure']) && (!array_key_exists('penalizeRot',$result) || $result['penalizeRot']!==false)) {
        recordRotTechnicalFailure($result);
    } elseif (empty($result['technical'])) {
        clearRotTechnicalFailure($result);
    }
}

function runStateOperation(array $input,$started) {
    global $rots,$gateway,$networkEvent;

    $networkEvent['route']='state';
    $error='';
    $addresses=validateAddresses($input,$error);
    if ($addresses===false) {
        sendJson(['ok'=>false,'error'=>$error],400);
        return;
    }
    $knownState=validateKnownState($input,$addresses,$error);
    if ($knownState===false) {
        sendJson(['ok'=>false,'error'=>$error],400);
        return;
    }
    $requestId=newRequestId();
    if ($requestId===false) {
        sendJson(['ok'=>false,'error'=>'REQUEST_ID_FAILED'],500);
        return;
    }
    $attempt=0;
    foreach (orderRotsForRouting($rots) as $rot) {
        $attempt++;
        $result=queryStateRot($rot,$requestId,$addresses,$knownState);
        recordAttempt($result,$attempt);
        if ($result['technical']) {
            continue;
        }
        $response=projectStateResponse($result['response']);
        $response['rotRoundTripMs']=$result['roundTripMs'];
        $response['relayMs']=(int)round((microtime(true)-$started)*1000);
        $response['attempts']=$attempt;
        $response['zeroConfirmationObservers']=min($gateway['maxZeroConfirmationObservers'],count($rots));
        $networkEvent['outcome']=$response['ok']===true?'READY_'.strtoupper(isset($response['mode'])?$response['mode']:'FULL'):'REJECTED';
        sendJson($response,$response['ok']===true?200:422);
        return;
    }
    $networkEvent['outcome']='UNAVAILABLE';
    sendJson(['ok'=>false,'error'=>$gateway['coin'].'_STATE_UNAVAILABLE'],503);
}
function runHistoryOperation(array $input,$started) {
    global $rots,$gateway,$networkEvent;

    $networkEvent['route']='history';
    $error='';
    $addresses=validateAddresses($input,$error);
    if ($addresses===false) {
        sendJson(['ok'=>false,'error'=>$error],400);
        return;
    }
    $requestId=newRequestId();
    if ($requestId===false) {
        sendJson(['ok'=>false,'error'=>'REQUEST_ID_FAILED'],500);
        return;
    }
    $attempt=0;
    foreach (orderRotsForRouting($rots) as $rot) {
        $attempt++;
        $result=queryHistoryRot($rot,$requestId,$addresses);
        recordAttempt($result,$attempt);
        if ($result['technical']) {continue;}
        $response=projectHistoryResponse($result['response']);
        $response['rotRoundTripMs']=$result['roundTripMs'];
        $response['relayMs']=(int)round((microtime(true)-$started)*1000);
        $response['attempts']=$attempt;
        $networkEvent['outcome']='READY_HISTORY';
        sendJson($response,200);
        return;
    }
    $networkEvent['outcome']='UNAVAILABLE';
    sendJson(['ok'=>false,'error'=>$gateway['coin'].'_HISTORY_UNAVAILABLE'],503);
}

function runTransactionOperation(array $input,$operation,$started) {
    global $rots,$gateway,$networkEvent;

    $networkEvent['route']=$operation==='broadcast'?'broadcast':'status';
    $error='';
    $request=validateTransactionRequest($input,$operation,$error);
    if ($request===false) {
        sendJson(['ok'=>false,'error'=>$error],400);
        return;
    }
    $requestId=newRequestId();
    if ($requestId===false) {
        sendJson(['ok'=>false,'error'=>'REQUEST_ID_FAILED'],500);
        return;
    }
    $attempt=0;
    $priorSubmissionUncertain=false;
    foreach (orderRotsForRouting($rots) as $rot) {
        $attempt++;
        $result=queryTransactionRot($rot,$requestId,$request);
        recordAttempt($result,$attempt);
        if ($result['technical']) {
            if ($request['command']==='send' && $result['submitted']) {
                $priorSubmissionUncertain=true;
            }
            continue;
        }
        $response=projectTransactionResponse($result['response']);
        $response['rotRoundTripMs']=$result['roundTripMs'];
        $response['relayMs']=(int)round((microtime(true)-$started)*1000);
        $response['attempts']=$attempt;
        if ($request['command']==='send') {
            $response['priorSubmissionUncertain']=$priorSubmissionUncertain;
        }
        $networkEvent['outcome']=$response['status'];
        sendJson($response,$response['ok']?200:422);
        return;
    }
    $error=$request['command']==='send'?'BROADCAST_UNAVAILABLE':'TRANSACTION_STATUS_UNAVAILABLE';
    $networkEvent['outcome']='UNAVAILABLE';
    sendJson([
        'ok'=>false,
        'coin'=>$gateway['coin'],
        'technical'=>true,
        'status'=>'UNAVAILABLE',
        'txid'=>$request['txid'],
        'error'=>$error,
        'relayMs'=>(int)round((microtime(true)-$started)*1000),
        'attempts'=>$attempt,
        'priorSubmissionUncertain'=>$request['command']==='send'?$priorSubmissionUncertain:false
    ],503);
}

function runZeroConfirmationOperation(array $input,$started) {
    global $rots,$gateway,$networkEvent;

    $networkEvent['route']='zeroConfirmation';
    $error='';
    $request=validateTransactionRequest($input,'zeroConfirmation',$error);
    if ($request===false) {
        sendJson(['ok'=>false,'error'=>$error],400);
        return;
    }
    if (array_key_exists('observer',$input)) {
        $configured=min($gateway['maxZeroConfirmationObservers'],count($rots));
        if (!is_int($input['observer']) || $input['observer']<0 || $input['observer']>=$configured) {
            sendJson(['ok'=>false,'error'=>'INVALID_OBSERVER'],400);
            return;
        }
        runZeroConfirmationObserverOperation($request,$input['observer'],$started);
        return;
    }
    $requestId=newRequestId();
    if ($requestId===false) {
        sendJson(['ok'=>false,'error'=>'REQUEST_ID_FAILED'],500);
        return;
    }
    $counts=['seen'=>0,'notSeen'=>0,'confirmed'=>0,'outputMismatch'=>0,'unavailable'=>0];
    $attempt=0;
    $observers=array_slice($rots,0,$gateway['maxZeroConfirmationObservers']);
    foreach ($observers as $rot) {
        $attempt++;
        $result=queryTransactionRot($rot,$requestId,$request);
        recordAttempt($result,$attempt);
        if ($result['technical']) {
            $counts['unavailable']++;
            continue;
        }
        $status=$result['response']['status'];
        if ($status==='SEEN') {$counts['seen']++;}
        elseif ($status==='NOT_SEEN') {$counts['notSeen']++;}
        elseif ($status==='CONFIRMED') {$counts['confirmed']++;}
        elseif ($status==='OUTPUT_MISMATCH' || $status==='REJECTED') {$counts['outputMismatch']++;}
        else {$counts['unavailable']++;}
    }
    $configured=count($observers);
    $available=$configured-$counts['unavailable'];
    $technical=$available===0;
    if ($technical) {$status='UNAVAILABLE';$ok=false;$httpStatus=503;}
    elseif ($counts['outputMismatch']>0) {$status='OUTPUT_MISMATCH';$ok=false;$httpStatus=422;}
    elseif ($counts['confirmed']>0) {$status='CONFIRMED';$ok=true;$httpStatus=200;}
    elseif ($counts['seen']>0) {$status='UNCONFIRMED';$ok=true;$httpStatus=200;}
    else {$status='NOT_SEEN';$ok=true;$httpStatus=200;}
    $response=array_merge([
        'ok'=>$ok,
        'coin'=>$gateway['coin'],
        'technical'=>$technical,
        'status'=>$status,
        'txid'=>$request['txid'],
        'address'=>$request['address'],
        'amountSats'=>$request['amountSats'],
        'configured'=>$configured,
        'available'=>$available
    ],$counts,[
        'relayMs'=>(int)round((microtime(true)-$started)*1000),
        'attempts'=>$attempt
    ]);
    $networkEvent['outcome']=$status;
    sendJson($response,$httpStatus);
}

function runZeroConfirmationObserverOperation(array $request,$observer,$started) {
    global $rots,$gateway,$networkEvent;

    $networkEvent['route']='zeroConfirmationObserver';
    $requestId=newRequestId();
    if ($requestId===false) {
        sendJson(['ok'=>false,'error'=>'REQUEST_ID_FAILED'],500);
        return;
    }
    $result=queryTransactionRot($rots[$observer],$requestId,$request);
    recordAttempt($result,1);
    $configured=min($gateway['maxZeroConfirmationObservers'],count($rots));
    $built=buildZeroConfirmationObserverResponse($request,$observer,$configured,$result,$started);
    $networkEvent['outcome']=$built['body']['status'];
    sendJson($built['body'],$built['httpStatus']);
}

function buildZeroConfirmationObserverResponse(array $request,$observer,$configured,array $result,$started) {
    global $gateway;

    $counts=['seen'=>0,'notSeen'=>0,'confirmed'=>0,'outputMismatch'=>0,'unavailable'=>0];
    if ($result['technical']) {
        $counts['unavailable']=1;
        $status='UNAVAILABLE';
        $ok=false;
        $technical=true;
        $httpStatus=503;
    } else {
        $rotStatus=$result['response']['status'];
        $technical=false;
        if ($rotStatus==='SEEN') {$counts['seen']=1;$status='UNCONFIRMED';$ok=true;$httpStatus=200;}
        elseif ($rotStatus==='NOT_SEEN') {$counts['notSeen']=1;$status='NOT_SEEN';$ok=true;$httpStatus=200;}
        elseif ($rotStatus==='CONFIRMED') {$counts['confirmed']=1;$status='CONFIRMED';$ok=true;$httpStatus=200;}
        else {$counts['outputMismatch']=1;$status='OUTPUT_MISMATCH';$ok=false;$httpStatus=422;}
    }
    $response=array_merge([
        'ok'=>$ok,
        'coin'=>$gateway['coin'],
        'technical'=>$technical,
        'status'=>$status,
        'txid'=>$request['txid'],
        'address'=>$request['address'],
        'amountSats'=>$request['amountSats'],
        'observer'=>$observer,
        'configured'=>$configured,
        'queried'=>1,
        'available'=>$technical?0:1
    ],$counts,[
        'rotRoundTripMs'=>$result['roundTripMs'],
        'relayMs'=>(int)round((microtime(true)-$started)*1000),
        'attempts'=>1
    ]);
    return ['body'=>$response,'httpStatus'=>$httpStatus];
}

function runGateway() {
    global $gateway,$networkEvent;

    $started=microtime(true);
    if ($gateway['operatorConfigurationError']!=='') {
        $error=$gateway['operatorConfigurationError']==='OPERATOR_CONFIGURATION_REQUIRED'?'OPERATOR_CONFIGURATION_REQUIRED':'OPERATOR_CONFIGURATION_INVALID';
        @error_log('CC-WALLET proxy: '.$error);
        sendJson(['ok'=>false,'error'=>$error],503);
        return;
    }
    $storageError='';
    $storageReady=initializeStorage($storageError);
    if ($storageReady) {
        $telemetryError='';
        initializeTelemetryStorage($telemetryError);
    }
    $requestMethod=isset($_SERVER['REQUEST_METHOD'])?$_SERVER['REQUEST_METHOD']:'';
    if ($requestMethod==='POST') {
        $networkEvent=['time'=>gmdate('c'),'route'=>'invalid','started'=>$started,'clientRequestBytes'=>0,'rotRequestBytes'=>0,'rotResponseBytes'=>0,'attempts'=>0,'rotOkCount'=>0,'rotErrorCount'=>0,'rotTimeoutCount'=>0];
        if (!$storageReady && $storageError!=='') {$networkEvent['storageError']=substr($storageError,0,64);}
    }
    $browserContext=browserRequestContext();
    if ($browserContext===false) {
        sendJson(['ok'=>false,'error'=>'CROSS_ORIGIN_REQUEST'],403);
        return;
    }
    if ($requestMethod==='OPTIONS') {
        if (!empty($browserContext['external'])) {
            if (!corsPreflightAllowed()) {sendJson(['ok'=>false,'error'=>'CROSS_ORIGIN_PREFLIGHT'],403);return;}
            sendCorsHeaders($browserContext,true);
            if (!headers_sent()) {http_response_code(204);header('Content-Length: 0');}
            return;
        }
        sendJson(['ok'=>true]);
        return;
    }
    if ($requestMethod!=='POST') {
        sendJson(['ok'=>false,'error'=>'METHOD_NOT_ALLOWED'],405);
        return;
    }
    $contentLength=isset($_SERVER['CONTENT_LENGTH'])?(int)$_SERVER['CONTENT_LENGTH']:0;
    if ($contentLength>0) {
        $networkEvent['clientRequestBytes']=$contentLength;
    }
    if ($contentLength>$gateway['maxRequestBytes']) {
        sendJson(['ok'=>false,'error'=>'REQUEST_TOO_LARGE'],413);
        return;
    }
    $raw=file_get_contents('php://input');
    if (is_string($raw)) {
        $networkEvent['clientRequestBytes']=strlen($raw);
    }
    if ($raw===false || strlen($raw)>$gateway['maxRequestBytes']) {
        sendJson(['ok'=>false,'error'=>'REQUEST_TOO_LARGE'],413);
        return;
    }
    $input=json_decode($raw,true);
    if (!is_array($input)) {
        sendJson(['ok'=>false,'error'=>'INVALID_JSON'],400);
        return;
    }
    if (!isset($input['operation']) || !is_string($input['operation'])) {
        sendJson(['ok'=>false,'error'=>'INVALID_OPERATION'],400);
        return;
    }
    if (!empty($browserContext['external'])) {
        sendCorsHeaders($browserContext);
        if (!in_array($input['operation'],['state','history','broadcast','transactionStatus','zeroConfirmation'],true)) {
            sendJson(['ok'=>false,'error'=>'CROSS_ORIGIN_OPERATION'],403);
            return;
        }
    }
    setRequestBudget($input['operation']);
    $networkEvent['proxyId']=$gateway['proxyId'];
    if ($input['operation']==='proxyPing') {
        runProxyPingOperation($input);
        return;
    }
    if ($input['operation']==='proxyInfo') {
        if (!isset($input['protocol']) || $input['protocol']!==1) {sendJson(['ok'=>false,'error'=>'INVALID_PROXY_INFO'],400);return;}
        runProxyInfoOperation();
        return;
    }
    if ($input['operation']==='proxyDirectory') {
        if (!isset($input['protocol']) || $input['protocol']!==1) {sendJson(['ok'=>false,'error'=>'INVALID_PROXY_DIRECTORY'],400);return;}
        runProxyDirectoryOperation();
        return;
    }
    if ($input['operation']==='proxyHello') {
        runProxyHelloOperation($input);
        return;
    }
    if ($input['operation']==='networkHour') {
        runNetworkHourOperation($input);
        return;
    }
    if ($input['operation']==='xHelpReport') {
        runXHelpReportOperation($input);
        return;
    }
    $coin=canonicalCoin(isset($input['coin'])?$input['coin']:'EFL');
    if ($coin===false || !configureCoin($coin)) {
        sendJson(['ok'=>false,'error'=>'INVALID_COIN'],400);
        return;
    }
    $networkEvent['coin']=$gateway['coin'];
    if ($input['operation']==='rotRegister') {
        runRotRegisterOperation($input);
        return;
    }
    if ($input['operation']==='rotRegistrationStatus') {
        runRotRegistrationStatusOperation($input);
        return;
    }
    if ($input['operation']==='state') {
        runStateOperation($input,$started);
        return;
    }
    if ($input['operation']==='history') {
        runHistoryOperation($input,$started);
        return;
    }
    if ($input['operation']==='broadcast' || $input['operation']==='transactionStatus') {
        runTransactionOperation($input,$input['operation'],$started);
        return;
    }
    if ($input['operation']==='zeroConfirmation') {
        runZeroConfirmationOperation($input,$started);
        return;
    }
    sendJson(['ok'=>false,'error'=>'INVALID_OPERATION'],400);
}

if (!defined('CC_WALLET_005_NO_RUN')) {
    register_shutdown_function('finishDirectoryReport');
    register_shutdown_function('finishXHelpReport');
    register_shutdown_function('finishNetworkHour');
    runGateway();
}
