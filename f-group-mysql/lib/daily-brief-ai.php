<?php
declare(strict_types=1);
require_once __DIR__.'/ai-client.php';

const BRIEF_VERSION='daily-v4';
const BRIEF_PROMPT=<<<'PROMPT'
你要替台灣企業的接單、庫存及出貨同仁寫一份簡短交班。
overview.text 用一至兩句說明建議先做哪件事、為什麼，以及後續怎麼接續。overview.groupIds 列出支撐整段概況的群組 ID。
groups 每組恰好一項，原樣保留 id。text 寫該組可以執行的下一步，直接說要查什麼或先完成什麼。正常工作給簡短建議即可，不必製造異常。
用台灣職場常用語，避免「工作關聯」、「需人工釐清」、「核對後再核對」等生硬或重複句型。可以建議對照接單原文補齊欄位，再依交貨順序覆核。依提供的優先程度說明順序。
數量、品名、庫存、金額、交期、單號和人員由程式另外顯示。正文不要寫入這些資料，不用占位符，群組代號只放在指定欄位。不要宣稱已處理、預測交期或自行指派人員。歷史模擬只能當作練習，不可推論目前營運。
PROMPT;

function briefSchema(): array
{
    return ['type'=>'object','required'=>['overview','groups'],'properties'=>[
        'overview'=>['type'=>'object','required'=>['text','groupIds'],'properties'=>[
            'text'=>['type'=>'string'],'groupIds'=>['type'=>'array','items'=>['type'=>'string']]]],
        'groups'=>['type'=>'array','items'=>['type'=>'object','required'=>['id','text'],
            'properties'=>['id'=>['type'=>'string'],'text'=>['type'=>'string']]]]]];
}

function briefCurrentPlan(array $plan): array
{
    $plan['tasks']=array_values(array_filter($plan['tasks'],static fn($task)=>empty($task['seed'])));
    $plan['groups']=array_values(array_filter($plan['groups'],static fn($group)=>empty($group['historical'])));
    $plan['shortages']=array_values(array_filter($plan['shortages'],static fn($row)=>$row['scenario']==='current'));
    return $plan;
}

function briefAnonymousFacts(array $plan): array
{
    $issues=['客戶待核對','交期待確認','缺少明細','訂單欄位不完整','商品、數量、單位或實重待確認',
        '商品待確認','訂購數量待確認','交易單位與主檔不符','實重待確認',
        '商品或數量待確認','辨識失敗，可人工接續','通知失敗','原訊息已收回，需釐清','示範來源，請核對原文'];
    $channelLabels=['LINE','LINE 語音','PHONE','FAX','庫存','LINE 示範','PHONE 示範','FAX 示範'];
    $groups=[];
    foreach($plan['groups'] as $group){
        if($group['historical']??false)continue;
        $safe=array_intersect_key($group,array_flip(['id','kind','rank','historical','reasons']));
        $safe['channels']=array_values(array_intersect(array_keys($group['channels']),$channelLabels));
        $safe['issues']=array_values(array_intersect($group['notes'],$issues));
        $groups[]=$safe;
    }
    return ['groups'=>$groups];
}

/** JSON fields carry evidence references. Prose is advice and never supplies facts. */
function briefNarrative(mixed $value,int $max,array $productNames): ?string
{
    if(!is_string($value))return null;
    $value=trim($value);
    if(mb_strlen($value)>$max || !preg_match('/^[\p{Han}，。；、：！？（）「」 ]+$/uD',$value))return null;
    $number='[零〇一二兩三四五六七八九十百千萬億壹貳參肆伍陸柒捌玖拾佰仟半]+';
    if(preg_match('/'.$number.'(?:筆|件|張|份|公斤|公克|箱|袋|包|元|塊|成|趴|天|週|月|日|號|點|時|分|秒)|(?:今天|明天|後天|下週|下月|月底|週[一二三四五六日天])(?:交貨|到貨|出貨|到期)|已(?:通知|出貨|補貨|結案|指派)|(?:保證|一定能|指派給)|[\p{Han}]{2,4}(?:先生|小姐)|(?:改訂|改用|加購|採購|購入|補進|庫存有)[\p{Han}]+/u',$value))
        return null;
    foreach($productNames as $name){
        if(is_string($name)&&mb_strlen($name)>1&&str_contains($value,$name))return null;
    }
    return $value;
}

function briefValidate(mixed $output,array $plan): array
{
    $expected=array_column(array_filter($plan['groups'],static fn($group)=>empty($group['historical'])),null,'id');
    if(!is_object($output)||count((array)$output)!==2||!property_exists($output,'overview')
        ||!is_array($output->groups??null)||!array_is_list($output->groups)
        ||count($output->groups)!==count($expected))
        throw new FarmAiException('invalid_brief');

    $productNames=$plan['narrativeProductNames']??array_column($plan['shortages']??[],'name');
    $summary=[];
    $seen=[];
    foreach($output->groups as $item){
        if(!is_object($item)||count((array)$item)!==2||!property_exists($item,'text')
            ||!is_string($item->id??null)||!isset($expected[$item->id])||isset($seen[$item->id]))
            throw new FarmAiException('invalid_brief');
        $seen[$item->id]=true;
        $text=briefNarrative($item->text,70,$productNames);
        if($text!==null)$summary[$item->id]=['id'=>$item->id,'members'=>$expected[$item->id]['members'],'text'=>$text];
    }

    $overview=null;
    $section=$output->overview;
    if(is_object($section)&&count((array)$section)===2&&is_array($section->groupIds??null)
        &&array_is_list($section->groupIds)&&$section->groupIds!==[]){
        $references=[];
        foreach($section->groupIds as $id){
            if(!is_string($id)||!isset($summary[$id])||isset($references[$id])){
                $references=[];
                break;
            }
            $references[$id]=true;
        }
        if($references)$overview=briefNarrative($section->text??null,120,$productNames);
    }
    if(!$summary)throw new FarmAiException('invalid_brief');
    $partial=$overview===null||count($summary)!==count($expected);
    return ['overview'=>$overview,'summary'=>array_values($summary),'partial'=>$partial];
}

function briefGenerate(FaxRecognitionClient $client,array $plan,string $private,bool $redo): array
{
    $plan=briefCurrentPlan($plan);
    if(!$plan['tasks'])return ['state'=>'empty','summary'=>[]];
    $anon=briefAnonymousFacts($plan);
    $key=hash('sha256',BRIEF_VERSION.'|'.$client->provider().'|'.$client->model().'|'.$plan['aiDigest']);
    $lock=@fopen($private.'/brief.lock','c+b');
    if(!$lock)throw new FarmAiException('cache_unavailable');
    try{
        if(!flock($lock,LOCK_EX|LOCK_NB))throw new FarmAiException('busy');
        $path=$private.'/brief.json';
        $old=is_file($path)?json_decode((string)file_get_contents($path)):null;
        $age=time()-($old->created??0);
        if(($old->key??null)===$key&&$age>=0&&$age<600&&(!$redo||$age<16)){
            $validated=briefValidate($old->output,$plan);
            return ['state'=>$validated['partial']?'partial':'cached','cached'=>true,'generated'=>$old->created]+$validated;
        }
        if(time()-(int)stream_get_contents($lock)<16)throw new FarmAiException('busy');
        $stamp=(string)time();
        if(!rewind($lock)||!ftruncate($lock,0)||fwrite($lock,$stamp)!==strlen($stamp)||!fflush($lock))
            throw new FarmAiException('cache_unavailable');
        $call=$client->generate(BRIEF_PROMPT,[['text'=>json_encode($anon,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]],briefSchema());
        $output=$call['json']??null;
        $validated=briefValidate($output,$plan);
        $created=time();
        $data=json_encode(compact('key','output','created'),JSON_THROW_ON_ERROR);
        if(@file_put_contents($path,$data)!==strlen($data))throw new FarmAiException('cache_unavailable');
        return ['state'=>$validated['partial']?'partial':'generated','cached'=>false,'generated'=>$created]+$validated;
    }finally{fclose($lock);}
}
