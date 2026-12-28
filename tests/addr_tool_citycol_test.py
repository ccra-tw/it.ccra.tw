"""回歸題（2026-12-28 繁英姊）：地址欄只寫到區、縣市與郵遞區號在另外的欄時，同名區（中正區、東區、西區）要靠旁欄判對。
12/28 大沈審查補題：地址縣市空白而縣市欄有值、數字型郵遞區號、只靠郵遞區號、地址與旁欄縣市衝突要標待確認。
全用假地址。用法：python3 tests/test_citycol.py <tools 所在的 addr-tool 根目錄>
修正前：中正區／東區／西區三列 zip 空白、大安區那列被判成苗栗泰安 → 失敗。"""
import os, sys, subprocess, tempfile, shutil
import openpyxl
root = os.path.abspath(sys.argv[1])
tmp = tempfile.mkdtemp(prefix='citycol_')
# 收據編號, 捐贈抬頭, 郵遞區號, 地址縣市, 縣市, 地址, 預期 zip 前三碼, 預期 city, 檢核說明要不要出現「請確認」
rows = [('A1', '測試甲', '100', '台北市', '', '中正區忠孝西路一段1號', '100', '臺北市中正區', False),
        ('A2', '測試乙', '701', '台南市', '', '東區大學路1號', '701', '臺南市東區', False),
        ('A3', '測試丙', '600', '嘉義市', '', '西區中山路1號', '600', '嘉義市西區', False),
        ('A4', '測試丁', '106', '台北市', '', '大安區新生南路三段1號', '106', '臺北市大安區', False),
        ('A5', '測試戊', '', '', '', '新北市板橋區文化路一段1號', '220', '新北市板橋區', False),
        ('A6', '測試己', '', '', '台南市', '東區大學路2號', '701', '臺南市東區', False),       # 地址縣市空白、縣市欄有值
        ('A7', '測試庚', 100, '', '', '中正區重慶南路一段2號', '100', '臺北市中正區', False),    # 數字型郵遞區號、只靠郵遞區號
        ('A8', '測試辛', '701', '', '', '東區大學路3號', '701', '臺南市東區', False),            # 文字型郵遞區號、只靠郵遞區號
        ('A9', '測試壬', '106', '台中市', '', '臺北市大安區新生南路三段2號', '106', '臺北市大安區', True),  # 衝突：依地址、標待確認
        ('A10', '測試癸', '110', '台北市', '', '臺北市信義區松仁路1號', '110', '臺北市信義區', False),   # 地址與旁欄一致：不標
        ('A11', '測試子', '110', '台北市', '', '信義區松仁路2號', '110', '臺北市信義區', False),   # 只寫信義區：不可猜成南投縣信義鄉
        ('A12', '測試丑', '744', '台南市', '', '新市區中興街1號', '744', '臺南市新市區', False)]   # 只寫新市區：不可猜成新北市
try:
    os.makedirs(os.path.join(tmp, 'data'))
    wb = openpyxl.Workbook(); ws = wb.active; ws.title = 't'
    ws.append(['收據編號', '捐贈抬頭', '郵遞區號', '地址縣市', '縣市', '地址'])
    for r in rows: ws.append(list(r[:6]))
    wb.save(os.path.join(tmp, 'data', 'a.xlsx'))
    env = dict(os.environ, ADDR_DATA=os.path.join(tmp, 'data'), ADDR_REPORT=os.path.join(tmp, 'report'))
    subprocess.run(['python3', os.path.join(root, 'tools', 'build.py')], cwd=root, env=env, check=True, capture_output=True)
    out = openpyxl.load_workbook(os.path.join(tmp, 'report', 'a_地址整理.xlsx'), read_only=True).worksheets[0]
    got = list(out.iter_rows(values_only=True)); h = got[0]; got = [dict(zip(h, x)) for x in got[1:]]
    # 先核對筆數與編號，避免 zip() 截短而少比（大沈 12/28）
    ids = [str(g.get('收據編號')) for g in got]
    want = [r[0] for r in rows]
    if ids != want:
        print('NG 筆數或編號不符：預期', want, '實得', ids); sys.exit(1)
    bad = 0
    for r, g in zip(rows, got):
        note = str(g.get('檢核說明') or '')
        ok = str(g['zip'] or '')[:3] == r[6] and g['city'] == r[7] and (('請確認' in note) == r[8])
        print('OK ' if ok else 'NG ', r[0], g['zip'], g['city'], note)
        bad += not ok
    print('比對', len(got), '筆，失敗', bad); sys.exit(1 if bad else 0)
finally:
    shutil.rmtree(tmp, ignore_errors=True)
