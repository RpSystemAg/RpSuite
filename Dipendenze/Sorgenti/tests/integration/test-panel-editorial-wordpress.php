<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 2) exit(2);
require $argv[1];
if (wp_get_environment_type() !== 'local' || !in_array(DB_NAME, ['rpsuite_fixture', 'rpsuite_acceptance'], true)
    || !str_starts_with(DB_HOST, '127.0.0.1:') || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') {
    throw new RuntimeException('An isolated loopback database and site are required');
}

function check_editorial(bool $ok, string $label): void {
    echo 'OBSERVATION ', wp_json_encode(['op'=>'panel_editorial', 'stage'=>$label, 'pass'=>$ok]), PHP_EOL;
    if (!$ok) throw new RuntimeException($label);
}

$administrators=get_users(['role'=>'administrator','number'=>1,'fields'=>'ID']);
wp_set_current_user((int)($administrators[0]??0));
check_editorial(current_user_can('edit_posts') && current_user_can('upload_files'), 'fixture administrator');
$rpc=new ReflectionMethod(PRSTUDIO_UC_MCP_V5::class,'dispatch_rpc');
$owner=['client_id'=>'wordpress-editorial-'.wp_generate_uuid4(),'scope'=>'prstudio.read prstudio.write'];
$objective='RpSuite editorial fixture ' . wp_generate_uuid4();
$send=function(string $operation,array $args,bool $read_only=false)use($rpc,$owner,$objective):array{
    $wire=$rpc->invoke(null,['jsonrpc'=>'2.0','id'=>1,'method'=>'tools/call',
        'params'=>['name'=>'prstudio_command','arguments'=>[
            'operation'=>$operation,'args'=>$args,'read_only'=>$read_only,
            'objective'=>$objective,
            'idempotency_key'=>'panel-'.wp_generate_uuid4(),
        ]]],$owner);
    $answer=$wire['result']??[];
    if (empty($answer) || !empty($answer['isError'])) {
        throw new RuntimeException($operation.' '.wp_json_encode($wire['error']??$answer['structuredContent']??[]));
    }
    return $answer['structuredContent']??[];
};
$prefix='legacy.content-seo.content-manage.';
$send($prefix.'create',['post_type'=>'post','status'=>'draft','title'=>'RpSuite editorial fixture','content'=>'Prima bozza']);
$draft=get_posts(['post_status'=>'draft','title'=>'RpSuite editorial fixture','numberposts'=>1]);
check_editorial(count($draft)===1 && $draft[0]->post_content==='Prima bozza','MCP creates an actual WordPress draft');
$id=(int)$draft[0]->ID;
$send($prefix.'update',['id'=>$id,'title'=>'RpSuite editorial updated','content'=>'Seconda bozza']);
check_editorial(get_post($id)->post_title==='RpSuite editorial updated','MCP updates the WordPress draft');
$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a5e8AAAAASUVORK5CYII=');
$file=wp_upload_bits('editorial-qa.png',null,$png);
if ($file['error']) throw new RuntimeException($file['error']);
$media=wp_insert_attachment(['post_mime_type'=>'image/png','post_title'=>'Immagine di prova'],
   $file['file'],$id,true);
check_editorial(is_int($media) && $media>0,'Local PNG attachment created');
$send('legacy.media-stories.media-manage.update',['id'=>$media,'title'=>'Titolo immagine','alt'=>'Testo alternativo','caption'=>'Didascalia','description'=>'Descrizione']);
$image=get_post($media);
check_editorial($image->post_title==='Titolo immagine' && $image->post_excerpt==='Didascalia' &&
  $image->post_content==='Descrizione' && get_post_meta($media,'_wp_attachment_image_alt',true)==='Testo alternativo',
  'MCP writes title, alt text, caption and description');
$send('legacy.media-stories.media-manage.update',['id'=>$media,'alt'=>'Solo alt modificato']);
$image=get_post($media);
check_editorial($image->post_title==='Titolo immagine' && $image->post_excerpt==='Didascalia' &&
  $image->post_content==='Descrizione' && get_post_meta($media,'_wp_attachment_image_alt',true)==='Solo alt modificato',
  'Partial image update preserves the omitted fields');
$send('legacy.media-stories.media-manage.update',['id'=>$media,'caption'=>'']);
check_editorial(get_post($media)->post_excerpt==='' && get_post($media)->post_title==='Titolo immagine',
  'Explicit empty caption clears the caption only');
$send($prefix.'set-featured-media',['post_id'=>$id,'media_id'=>$media]);
check_editorial(get_post_thumbnail_id($id)===$media,'MCP sets featured image');
$send($prefix.'remove-featured-media',['post_id'=>$id]);
check_editorial(get_post_thumbnail_id($id)===0 && get_post($media)->post_type==='attachment',
 'MCP removes featured image and keeps the attachment');

$posts=$send($prefix.'list',['post_type'=>'post','status'=>'draft','page'=>1,'per_page'=>1,'search'=>'RpSuite editorial updated'],true)['data'];
check_editorial($posts['page']===1 && $posts['total']===1 && (int)$posts['items'][0]['id']===$id,
    'MCP locates the actual draft with paged WordPress search');
$attachments=$send('legacy.media-stories.media-manage.list',['page'=>1,'per_page'=>1,'search'=>'Titolo immagine'],true)['data'];
check_editorial($attachments['page']===1 && $attachments['total']===1 && (int)$attachments['items'][0]['id']===$media,
    'MCP locates the exact image with media search');
$metadata=$send('legacy.media-stories.media-manage.get',['id'=>$media],true)['data'];
check_editorial((int)$metadata['id']===$media && $metadata['alt']==='Solo alt modificato'
    && $metadata['modified_gmt']===get_post_modified_time(DATE_ATOM,true,get_post($media)),
    'MCP reads the selected attachment and its exact concurrency timestamp');
