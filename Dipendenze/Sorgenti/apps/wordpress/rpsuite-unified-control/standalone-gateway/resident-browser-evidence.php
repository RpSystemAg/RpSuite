<?php
declare(strict_types=1);

const RPSG_BROWSER_EVIDENCE_BYTES=6291456;
const RPSG_BROWSER_EVIDENCE_TTL=3600;

function rpsg_browser_evidence_dir(): string {
    $dir=rpsg_state_dir().DIRECTORY_SEPARATOR.'resident-browser-evidence';
    if (is_link($dir)||(!is_dir($dir)&&!@mkdir($dir,0700)&&!is_dir($dir))) {
        throw new RpsgResidentBrowserError('browser_evidence_storage',503,'Private browser evidence storage is unavailable.');
    }
    return $dir;
}

function rpsg_browser_store_evidence(RpsgResidentBrowserBroker $broker,string $device,string $route,array $body): array {
    $task=$body['task_id']??null;
    $lease=$body['lease_token']??null;
    if (!is_string($task)||!is_string($lease)) throw new RpsgResidentBrowserError('browser_evidence_lease',409,'The original task lease is required.');
    $identity=$broker->artifactLease($device,$task,$lease);
    $dimensions=[];
    $mime=$body['mime_type']??null;
    $encoded=$body['data']??null;
    if ($route==='/artifact/screenshot') {
        $image=$body['image']??null;
        if (!is_string($image)||!preg_match('#^data:(image/(?:png|jpeg|webp));base64,#D',$image,$prefix)) {
            throw new RpsgResidentBrowserError('browser_evidence_format',400,'A PNG, JPEG or WebP capture is required.');
        }
        $mime=$prefix[1];
        $encoded=substr($image,strlen($prefix[0]));
    }
    $raw=is_string($encoded)&&strlen($encoded)<=4*ceil(RPSG_BROWSER_EVIDENCE_BYTES/3)?base64_decode($encoded,true):false;
    if (!is_string($raw)||$raw===''||strlen($raw)>RPSG_BROWSER_EVIDENCE_BYTES) {
        throw new RpsgResidentBrowserError('browser_evidence_size',400,'The evidence is empty, malformed or larger than 6 MiB.');
    }
    $sha=hash('sha256',$raw);
    if ($route==='/artifact/screenshot') {
        $imageInfo=@getimagesizefromstring($raw);
        if (!is_array($imageInfo)||($imageInfo['mime']??'')!==$mime||$imageInfo[0]*$imageInfo[1]>28000000) {
            throw new RpsgResidentBrowserError('browser_evidence_format',400,'The screenshot format or dimensions are invalid.');
        }
        $dimensions=['width'=>$imageInfo[0],'height'=>$imageInfo[1]];
    } elseif ($mime!=='application/pdf'||!str_starts_with($raw,'%PDF-')
        ||!preg_match('/%%EOF[\x09\x0a\x0c\x0d\x20]*$/D',substr($raw,-128))
        ||!is_string($body['sha256']??null)||!hash_equals($sha,$body['sha256'])) {
        throw new RpsgResidentBrowserError('browser_evidence_integrity',409,'Expected a complete PDF and its exact digest.');
    }
    $dir=rpsg_browser_evidence_dir();
    $lockPath=$dir.'/store.lock';
    $lock=is_link($lockPath)?false:@fopen($lockPath,'c+b');
    if ($lock===false) throw new RpsgResidentBrowserError('browser_evidence_storage',503,'Evidence storage lock unavailable.');
    try {
        if (!flock($lock,LOCK_EX)) throw new RpsgResidentBrowserError('browser_evidence_storage',503,'Evidence storage lock unavailable.');
        $count=0;
        $threshold=time()-RPSG_BROWSER_EVIDENCE_TTL;
        foreach (new FilesystemIterator($dir,FilesystemIterator::SKIP_DOTS) as $entry) {
            if ($entry->isLink()||!$entry->isFile()||!preg_match('/^[a-f0-9]{32}\.json$/D',$entry->getFilename())) continue;
            if ($entry->getMTime()<$threshold&&@unlink($entry->getPathname())) continue;
            $count++;
        }
        if ($count>=64) throw new RpsgResidentBrowserError('browser_evidence_capacity',507,'The browser evidence store is full.');
        $id=rpsg_id(16);
        $receipt=['artifact_id'=>$id,'task_id'=>$task,'mime_type'=>$mime,'sha256'=>$sha,'bytes'=>strlen($raw),
            'expires_gmt'=>gmdate('c',time()+RPSG_BROWSER_EVIDENCE_TTL),'persisted'=>true,'verified'=>true]+$dimensions;
        $stored=json_encode($receipt+['owner'=>$identity['owner'],'data'=>base64_encode($raw)],JSON_THROW_ON_ERROR);
        $temporary=tempnam($dir,'.capture-');
        if (!is_string($temporary)) throw new RpsgResidentBrowserError('browser_evidence_storage',503,'Evidence staging failed.');
        try {
            @chmod($temporary,0600);
            if (file_put_contents($temporary,$stored)!==strlen($stored)||!@rename($temporary,$dir.'/'.$id.'.json')) {
                throw new RpsgResidentBrowserError('browser_evidence_storage',503,'Evidence persistence failed.');
            }
        } finally {
            if (is_file($temporary)) @unlink($temporary);
        }
        return $receipt;
    } finally {
        flock($lock,LOCK_UN);
        fclose($lock);
    }
}

function rpsg_browser_read_evidence(string $id,string $owner,?string $task=null): ?array {
    if (!preg_match('/^[a-f0-9]{32}$/D',$id)) return null;
    $path=rpsg_browser_evidence_dir().'/'.$id.'.json';
    $mtime=is_link($path)?false:@filemtime($path);
    if ($mtime===false||$mtime<time()-RPSG_BROWSER_EVIDENCE_TTL) return null;
    $value=@file_get_contents($path,false,null,0,8500000);
    $row=is_string($value)?json_decode($value,true):null;
    if (!is_array($row)||!hash_equals((string)($row['owner']??''),$owner)
        ||($task!==null&&($row['task_id']??null)!==$task)) return null;
    $bytes=base64_decode((string)($row['data']??''),true);
    if (!is_string($bytes)||strlen($bytes)!==($row['bytes']??0)||!hash_equals((string)($row['sha256']??''),hash('sha256',$bytes))) return null;
    unset($row['owner']);
    return $row;
}

function rpsg_browser_job_result(array $job,string $owner): array {
    $task=(string)$job['task_id'];
    $job['job_id']='browser_'.$task;
    $job['provider']='rpconnector_browser';
    if (!$job['terminal']) $job['next_action']=['tool'=>'prstudio_job','arguments'=>['job_id'=>$job['job_id']]];
    $result=(array)($job['result']??[]);
    $artifact=$result['artifact']??$result['pdfArtifact']??null;
    $evidence=null;
    if (is_array($artifact)&&is_string($artifact['artifact_id']??null)) {
        $evidence=rpsg_browser_read_evidence($artifact['artifact_id'],$owner,$task);
        if ($evidence) {
            $uri='rpsuite://resident-evidence/'.$evidence['artifact_id'];
            $job['browser_evidence_delivery']=[['available'=>true,'uri'=>$uri,'mime_type'=>$evidence['mime_type'],
                'sha256'=>$evidence['sha256'],'bytes'=>$evidence['bytes']]];
            if (str_starts_with($evidence['mime_type'],'image/')) {
                $job['image_delivery']=['available'=>true,'status'=>'mcp_image_block','sha256'=>$evidence['sha256'],
                    'mime_type'=>$evidence['mime_type'],'bytes'=>$evidence['bytes']];
            }
        } else {
            $job['browser_evidence_delivery']=[['available'=>false,'reason'=>'browser_evidence_unavailable']];
        }
    }
    $mcp=rpsg_tool_result($job,empty($job['ok']));
    if ($evidence&&str_starts_with($evidence['mime_type'],'image/')) {
        $mcp['content'][]=['type'=>'image','mimeType'=>$evidence['mime_type'],'data'=>$evidence['data']];
    }
    return $mcp;
}
