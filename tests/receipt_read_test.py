# -*- coding: utf-8 -*-
"""lib/receipt_read.py 測試（全部虛構資料）。用法：python3 tests/receipt_read_test.py <lib 目錄>"""
import json, os, subprocess, sys, tempfile
from openpyxl import Workbook
LIB = sys.argv[1] if len(sys.argv) > 1 else os.path.join(os.path.dirname(__file__), '..', 'lib')
fail = 0; n = 0
def ok(c, m):
    global fail, n
    n += 1; print(('  ✅ ' if c else '  ❌ ') + m)
    if not c: fail += 1
def run(path, *a):
    return json.loads(subprocess.run([sys.executable, os.path.join(LIB, 'receipt_read.py'), path, *a], capture_output=True, text=True, check=True).stdout)

d = tempfile.mkdtemp()
# ① ibon 整理後格式：三個工作表，標題列在第 3 列，有合計列
wb = Workbook(); ws = wb.active; ws.title = '收據'
ws.append(['只有Y']); a = wb.create_sheet('全部訂單'); wb.create_sheet('補印')
a.append(['ibon 物資捐贈 7-8 月']); a.append([])
a.append(['收據號碼', '訂單編號', '訂購人', '收件人', '收件人行動電話', '送貨郵遞區號', '送貨地點', '產品名稱', '訂單數量', 'zip', 'city', 'address', '收據', '檢核說明', '重複字'])
a.append(['', 'A001', '甲先生', '王測試', '0900000001', '100', '臺北市中正區測試路1號', '救助套餐', 2, '100', '臺北市中正區', '測試路1號', 'Y', '', ''])
a.append(['', 'A002', '乙小姐', '愛心捐贈', '', '', '愛心捐贈', '救助套餐', 1, '', '', '', 'N', '愛心捐贈', ''])
a.append(['', '', '', '', '', '', '', '合計', 3])
p1 = os.path.join(d, 'ibon.xlsx'); wb.save(p1)
r = run(p1)
ok(r['sheet'] == '全部訂單', '有「全部訂單」就用它（不用第一張「收據」）')
ok(r['header_row'] == 3, '標題列不在第一列也找得到（第 3 列）')
ok(r['mapping']['name'] == '收件人', '姓名優先用「收件人」，不是「訂購人」')
ok(len(r['rows']) == 2, '合計列（姓名、地址都空）不匯入')
ok(r['rows'][0]['qty'] == 2 and r['rows'][0]['send'] is True and r['rows'][1]['send'] is False, '數量轉整數、收據 Y/N 轉布林')
ok(r['rows'][0]['zip'] == '100' and r['rows'][0]['address'] == '測試路1號', '沿用檔案裡已切好的 zip／address')
ok(r['missing'] == [], '必要欄位都對到')
# ② 家庭雲端原始格式：欄名不同、沒有收據欄
wb = Workbook(); ws = wb.active; ws.title = '工作表1'
ws.append(['項次', '平台訂單編號', '收件人', '電話', '地址', '商品', '數量'])
ws.append([1, 'F-1', '林測試', '0911', '新北市永和區測試街2號', '生活用品', '1'])
p2 = os.path.join(d, 'family.xlsx'); wb.save(p2)
r = run(p2)
ok(r['mapping'].get('order_no') == '平台訂單編號' and r['mapping'].get('raw_addr') == '地址', '家庭雲端欄名對得到')
ok(r['rows'][0]['send'] is None, '沒有收據欄時回 None（交檢核畫面決定）')
# 12/08 業務單位：企業團體名單的品項欄標題是「捐贈品項」，原本對不到 → 品名全空
wb = Workbook(); ws = wb.active; ws.title = '工作表1'
ws.append(['收件人', '地址', '數量', '捐贈品項'])
ws.append(['丙測試', '臺北市中正區測試路3號', 1, '測試民生包'])
p3 = os.path.join(d, 'corp.xlsx'); wb.save(p3)
r = run(p3)
ok(r['mapping'].get('product') == '捐贈品項' and r['rows'][0]['product'] == '測試民生包', '品項欄標題「捐贈品項」對得到，品名不再是空白')
# 12/08 業務單位（B 批）：品項欄的「(購買者本人不會收到商品)」匯入時刪掉，全形半形括號都處理
wb = Workbook(); ws = wb.active; ws.title = '工作表1'
ws.append(['收件人', '地址', '數量', '商品名稱'])
ws.append(['丁測試', '臺北市中正區測試路4號', 1, '愛心餐盒(購買者本人不會收到商品)'])
ws.append(['戊測試', '臺北市中正區測試路5號', 1, '愛心餐盒 （購買者本人不會收到商品）'])
ws.append(['己測試', '臺北市中正區測試路6號', 1, '愛心餐盒（大）'])
p4 = os.path.join(d, 'noship.xlsx'); wb.save(p4)
r = run(p4)
ok([x['product'] for x in r['rows']] == ['愛心餐盒', '愛心餐盒', '愛心餐盒（大）'], '品項附註「(購買者本人不會收到商品)」刪掉（半形／全形／前有空白），其他括號不動')
# ④ DLC 名單（12/17）：無收件人欄、縣市與郵遞區號獨立、另有「愛心勸募義工姓名」
wb = Workbook(); ws = wb.active; ws.title = '2026愛無限1919格式'
ws.append(['收據編號', '編號', '捐贈抬頭', '捐贈人電話', '捐贈品項', '數量', '郵遞區號', '地址縣市', '地址', '愛心勸募義工姓名'])
ws.append(['R1', '1', '庚測試公司', '02-0000', '愛心箱', 2, '600', '嘉義市', '西區測試街1號', '辛義工'])
ws.append(['R2', '2', '壬測試', '', '愛心箱', 1, '100', '台北市', '臺北市中正區測試路7號', '辛義工'])
p5 = os.path.join(d, 'dlc.xlsx'); wb.save(p5)
r = run(p5)
ok(r['mapping'].get('name') == '捐贈抬頭', 'DLC：收件人取「捐贈抬頭」，不取「愛心勸募義工姓名」')
ok(r['rows'][0]['name'] == '庚測試公司' and r['rows'][0]['mobile'] == '02-0000' and r['rows'][0]['raw_zip'] == '600', 'DLC：讀到捐贈人電話與郵遞區號')
ok(r['rows'][0]['raw_addr'] == '嘉義市西區測試街1號', 'DLC：地址沒有縣市時補上「地址縣市」')
ok(r['rows'][1]['raw_addr'] == '臺北市中正區測試路7號', 'DLC：地址已有縣市（臺／台寫法不同）不重複補')
wb = Workbook(); ws = wb.active; ws.append(['地址', '數量', '業務姓名']); ws.append(['臺北市測試路8號', 1, '癸業務'])
p6 = os.path.join(d, 'noname.xlsx'); wb.save(p6)
r = run(p6)
ok('name' in r['missing'], '只有經手人「姓名」欄時不當成收件人，列為缺欄')
# ⑤ 大沈 12/17 複審回歸案例
wb = Workbook(); ws = wb.active; ws.append(['收件人', '地址', '勸募物資數量']); ws.append(['子測試', '臺北市中正區測試路9號', 3])
p7 = os.path.join(d, 'qtyfb.xlsx'); wb.save(p7)
r = run(p7)
ok(r['mapping'].get('qty') == '勸募物資數量' and r['rows'][0]['qty'] == 3, '數量後備不受經手人排除影響（「勸募物資數量」仍認得）')
wb = Workbook(); ws = wb.active; ws.append(['義工捐贈人姓名', '地址', '數量']); ws.append(['丑測試', '臺北市中正區測試路10號', 1])
p8 = os.path.join(d, 'volunteer_donor.xlsx'); wb.save(p8)
r = run(p8)
ok(r['mapping'].get('name') == '義工捐贈人姓名', '「義工捐贈人姓名」是捐贈人，仍當收件人')
wb = Workbook(); ws = wb.active; ws.append(['愛心勸募義工姓名', '捐贈人姓名', '地址', '數量']); ws.append(['寅義工', '卯測試', '臺北市中正區測試路11號', 1])
p9 = os.path.join(d, 'both.xlsx'); wb.save(p9)
r = run(p9)
ok(r['mapping'].get('name') == '捐贈人姓名', '同時有義工姓名與捐贈人姓名時取捐贈人')
wb = Workbook(); ws = wb.active; ws.append(['收件人', '地址縣市', '地址', '數量'])
for row in [['甲', '新北', '新北市板橋區測試路1號', 1], ['乙', '新北', '板橋區測試路1號', 1], ['丙', '新北市', '臺北市中正區測試路1號', 1],
            ['丁', '臺中', '西區測試路1號', 1], ['戊', '新北市', '新北板橋區測試路1號', 1], ['己', '火星', '中區測試路1號', 1]]:
    ws.append(row)
p10 = os.path.join(d, 'city.xlsx'); wb.save(p10)
r = run(p10); a = [(x['raw_addr'], x['check_note']) for x in r['rows']]
ok(a[0] == ('新北市板橋區測試路1號', ''), '縣市欄簡稱＋地址已有全名：不動')
ok(a[1] == ('新北市板橋區測試路1號', ''), '縣市欄簡稱「新北」補成全名「新北市」')
ok(a[2][0] == '臺北市中正區測試路1號' and '待確認' in a[2][1], '縣市欄與地址縣市不一致：地址不動、標待確認')
ok(a[3] == ('台中市西區測試路1號', ''), '簡稱「臺中」補成「台中市」')
ok(a[4] == ('新北板橋區測試路1號', ''), '地址開頭是簡稱：不重複補')
ok(a[5][0] == '中區測試路1號' and '無法辨識' in a[5][1], '縣市欄認不得：不補、標待確認')
# ⑥ --prep-city：就地把縣市補進工作檔地址欄（給地址整理工具）
import shutil
from openpyxl import load_workbook
p11 = os.path.join(d, 'prep.xlsx'); shutil.copy(p10, p11)
out = json.loads(subprocess.run([sys.executable, os.path.join(LIB, 'receipt_read.py'), p11, '--prep-city'], capture_output=True, text=True, check=True).stdout)
col = [c.value for c in load_workbook(p11).active['C']][1:]
ok(out['prepped'] == 2 and col[1] == '新北市板橋區測試路1號' and col[3] == '台中市西區測試路1號' and col[2] == '臺北市中正區測試路1號' and col[5] == '中區測試路1號',
   '--prep-city 只補能確定的兩格，不一致與認不得的不動')
# ⑦ 大沈 12/20 複審（eed68ed）回歸案例
wb = Workbook(); ws = wb.active; ws.append(['捐贈經手人姓名', '捐贈人姓名', '地址', '數量']); ws.append(['辰經手', '巳測試', '臺北市中正區測試路12號', 1])
ph = os.path.join(d, 'handler.xlsx'); wb.save(ph)
r = run(ph)
ok(r['mapping'].get('name') == '捐贈人姓名' and r['rows'][0]['name'] == '巳測試', '「捐贈經手人姓名」排在前面也不當收件人，取「捐贈人姓名」')
wb = Workbook(); ws = wb.active; ws.append(['收件人', '地址縣市', '地址', '數量'])
ws.append(['午測試', '新北市', '臺北中正區測試路1號', 1]); ws.append(['未測試', '火星', '臺北市中正區測試路2號', 1]); ws.append(['申測試', '新竹縣', '新竹竹北市測試路3號', 1])
pc = os.path.join(d, 'cityshort.xlsx'); wb.save(pc)
r = run(pc)
ok(r['rows'][0]['raw_addr'] == '臺北中正區測試路1號' and '與地址開頭不同' in r['rows'][0]['check_note'], '縣市欄「新北市」配地址簡稱「臺北中正區」：不補成「新北市臺北…」、標待確認')
ok(r['rows'][1]['raw_addr'] == '臺北市中正區測試路2號' and '無法辨識' in r['rows'][1]['check_note'], '縣市欄「火星」配完整地址：標待確認（不再空白）')
ok(r['rows'][2]['raw_addr'] == '新竹竹北市測試路3號' and r['rows'][2]['check_note'] == '', '簡稱「新竹」同時對到市與縣，縣市欄是其中之一：不動、不標')
wb = Workbook(); ws = wb.active; ws.append(['收件人', '地址縣市', '地址', '數量'])
ws.append(['酉測試', '嘉義市', '西區測試街1號', '=1+2']); ws.append(['戌測試', '新北市', '臺北中正區測試路1號', 1])
pf = os.path.join(d, 'formula.xlsx'); wb.save(pf)
# openpyxl 寫的公式沒有計算快取；用 Excel 的方式補一份快取值：直接改 XML 加 <v>3</v>
import zipfile, re as _re
tmp = pf + '.tmp'
with zipfile.ZipFile(pf) as zi, zipfile.ZipFile(tmp, 'w', zipfile.ZIP_DEFLATED) as zo:
    for it in zi.infolist():
        data = zi.read(it.filename)
        if it.filename == 'xl/worksheets/sheet1.xml':
            data = _re.sub(rb'(<c r="D2"[^>]*>)<f>1\+2</f><v\s*/>|(<c r="D2"[^>]*>)<f>1\+2</f>(<v></v>)?', lambda m: (m.group(1) or m.group(2)) + b'<f>1+2</f><v>3</v>', data)
        zo.writestr(it, data)
os.replace(tmp, pf)
ok(run(pf)['rows'][0]['qty'] == 3, '前提：原檔公式數量格讀得到計算快取 3')
pw = os.path.join(d, 'formula_work.xlsx'); shutil.copy(pf, pw)
out = json.loads(subprocess.run([sys.executable, os.path.join(LIB, 'receipt_read.py'), pw, '--prep-city'], capture_output=True, text=True, check=True).stdout)
r = run(pw, '--prepped')
ok(out['prepped'] == 1 and r['rows'][0]['qty'] == 3 and r['rows'][0]['raw_addr'] == '嘉義市西區測試街1號', '--prep-city 改寫工作檔後重讀，公式數量仍是 3（不再變 0）')
ok(r['mapping'].get('city_note') == '縣市待確認' and '與地址開頭不同' in r['rows'][1]['check_note'] and r['rows'][0]['check_note'] == '', '--prep-city 把待確認說明寫進工作檔新欄，重讀（模擬整理後報表）預覽仍看得到')
ok(r['rows'][1]['check_note'].count('縣市待確認') == 1, '重讀時不重算縣市，待確認說明不重複')
# ⑧ 大沈 12/20 三審（9d7b321）：原檔自帶「縣市待確認」欄（空白／過期）與重複整理
def prep_and_read(src, name):
    w = os.path.join(d, name); shutil.copy(src, w)
    o = json.loads(subprocess.run([sys.executable, os.path.join(LIB, 'receipt_read.py'), w, '--prep-city'], capture_output=True, text=True, check=True).stdout)
    return o, w
wb = Workbook(); ws = wb.active; ws.append(['收件人', '地址縣市', '地址', '數量', '縣市待確認'])
ws.append(['亥測試', '新北市', '臺北中正區測試路1號', 1, '']); ws.append(['甲測試', '火星', '臺北市中正區測試路2號', 1, None])
pb = os.path.join(d, 'blankcol.xlsx'); wb.save(pb)
o, w = prep_and_read(pb, 'blankcol_work.xlsx')
hdr = [c.value for c in load_workbook(w).active[1]]
r = run(w, '--prepped')
ok(hdr.count('縣市待確認') == 1, '原檔自帶空白「縣市待確認」欄：整理後工作檔只剩一欄（本次寫入）')
ok('與地址開頭不同' in r['rows'][0]['check_note'] and '無法辨識' in r['rows'][1]['check_note'], '原檔自帶空白同名欄：兩列警示仍在（不再被空白欄蓋掉）')
wb = Workbook(); ws = wb.active; ws.append(['收件人', '地址縣市', '地址', '數量', '縣市待確認'])
ws.append(['乙測試', '嘉義市', '西區測試街1號', 1, '地址縣市待確認（舊的說明）'])
ps_ = os.path.join(d, 'stale.xlsx'); wb.save(ps_)
o, w = prep_and_read(ps_, 'stale_work.xlsx')
r = run(w, '--prepped')
ok(r['rows'][0]['raw_addr'] == '嘉義市西區測試街1號' and r['rows'][0]['check_note'] == '', '原檔帶過期說明：整理後以本次結果為準（補對、說明清空）')
r = run(ps_)
ok(r['rows'][0]['check_note'] == '' and 'city_note' not in r['mapping'], '沒帶 --prepped 讀原檔：忽略檔案自帶的同名欄，照常重算')
o1, w = prep_and_read(pb, 'twice_work.xlsx')
o2 = json.loads(subprocess.run([sys.executable, os.path.join(LIB, 'receipt_read.py'), w, '--prep-city'], capture_output=True, text=True, check=True).stdout)
hdr = [c.value for c in load_workbook(w).active[1]]
r = run(w, '--prepped')
ok(hdr.count('縣市待確認') == 1 and o2['prepped'] == 0, '同一工作檔整理兩次：仍只有一欄、不重複補縣市')
ok([x['check_note'].count('縣市待確認') for x in r['rows']] == [1, 1], '整理兩次後重讀：每列警示各一則，不重複、不消失')
# ③ 對不到必要欄位
wb = Workbook(); ws = wb.active; ws.append(['甲', '乙']); ws.append(['1', '2'])
p3 = os.path.join(d, 'bad.xlsx'); wb.save(p3)
r = run(p3)
ok(r['rows'] == [] and 'name' in r['missing'], '對不到姓名／地址時不輸出資料、列出缺的欄位')
print(('❌ 失敗 %d／%d' % (fail, n)) if fail else ('✅ 全部通過 %d 項' % n))
sys.exit(1 if fail else 0)
