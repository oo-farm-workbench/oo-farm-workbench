<?php
declare(strict_types=1);

function printText(mixed $text): string
{
    return htmlspecialchars((string)$text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
}

function printMoney(mixed $amount): string
{
    if ($amount===null || $amount==='') return '';
    [$whole,$fraction]=array_pad(explode('.',(string)$amount,2),2,'');
    $sign=str_starts_with($whole,'-')?'−':'';
    return $sign.'NT$ '.preg_replace('/\B(?=(\d{3})+(?!\d))/',',',ltrim($whole,'-')).'.'.str_pad($fraction,2,'0');
}

function printTable(array $headers,iterable $rows,array $moneyColumns): void
{
    echo '<table><thead><tr>';
    foreach($headers as $header) echo '<th scope="col">'.printText($header).'</th>';
    echo '</tr></thead><tbody>';
    $empty=true;
    foreach ($rows as $row) {
        $empty=false;
        echo '<tr>';
        foreach($row as $index=>$cell) echo '<td>'.printText(in_array($index,$moneyColumns,true)?printMoney($cell):$cell).'</td>';
        echo '</tr>';
    }
    if ($empty) echo '<tr><td colspan="'.count($headers).'">沒有符合條件的紀錄。</td></tr>';
    echo '</tbody></table>';
}
?>
<!doctype html>
<html lang="zh-Hant">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= printText($statement['title']) ?></title>
<style>
  @page { size: A4 portrait; margin: 14mm; }
  * { box-sizing: border-box; }
  body { margin: 0; background: #f8f8ef; color: #203f2a; font: 14px/1.5 system-ui, sans-serif; }
  main { max-width: 920px; margin: 1rem auto; padding: 1.2rem; background: white; }
  h1, h2, p { margin: 0 0 .5rem; }
  h2 { margin-top: 1.25rem; }
  button { margin-bottom: 1rem; padding: .55rem .9rem; border: 1px solid #203f2a; border-radius: .5rem; background: #203f2a; color: white; font: inherit; cursor: pointer; }
  dl { display: grid; grid-template-columns: repeat(3,minmax(0,1fr)); gap: .35rem .8rem; padding: .7rem; border: 1px solid #c9d6c4; }
  dd { margin: 0; font-weight: 700; }
  table { width: 100%; table-layout: fixed; border-collapse: collapse; }
  th, td { border-bottom: 1px solid #c9d6c4; padding: .35rem; text-align: left; overflow-wrap: anywhere; vertical-align: top; }
  @media print {
    body { color: #111; background: #fff; font-size: 9pt; }
    main { margin: 0; padding: 0; max-width: none; }
    button { display: none; }
    thead { display: table-header-group; }
    h2 { break-after: avoid; }
    dl, tr { break-inside: avoid; }
  }
</style>
<main>
<button type="button" onclick="window.print()">列印／另存 PDF</button>
<p>OOO 農產公司</p>
<h1><?= printText($statement['title']) ?></h1>
<p><?= printText($statement['name'].'（'.$statement['party'].'） · '.$statement['period'].' · TWD') ?></p>
<p>產生時間／目前餘額查詢時間 <?= printText($statement['generated']) ?></p>
<p>模擬資料・非正式會計憑證。補登會依有效日期重算歷史月份。</p>
<?php if ($statement['provisional']): ?><p>本月尚未結束或尚未開始，金額為截至查詢時間的暫計結果。</p><?php endif; ?>
<dl>
<?php foreach (reportSummaryLabels($statement['provisional']) as $key=>$label): ?>
<div><dt><?= printText($label) ?></dt><dd><?= printText(printMoney($statement['summary'][$key])) ?></dd></div>
<?php endforeach; ?>
</dl>
<h2>原始交易明細</h2>
<?php
$transactions=(function()use($statement){
    foreach ($statement['transactions'] as $r) {
        yield [$r[0],$r[2].'／'.$r[3],trim(($r[7]??'').' '.($r[8]??'').' '.($r[9]??'')),
            trim(($r[10]??'').' '.$r[11]),$r[12],$r[13],$r[14]];
    }
})();
printTable(['交易日期','憑證／來源','品項與規格','計價量','快照單價','明細金額','憑證總額（首列）'],$transactions,[4,5,6]);
?>
<h2>收付款與沖回明細</h2>
<?php
$payments=(function()use($statement){
    foreach ($statement['payments'] as $r) {
        yield [$r[5],$r[0].' '.$r[1].($r[15]?'／'.$r[15]:''),$r[9].'／'.$r[10],$r[7],$r[8],$r[11],
            implode(' · ',array_filter([$r[6],$r[12],$r[13],$r[14],$r[17]]))];
    }
})();
printTable(['有效日期','異動／付款單號','憑證／來源','方式','全額（首列）','分配金額','登錄時間／人員／備註與原因'],$payments,[4,5]);
?>
</main>
</html>
