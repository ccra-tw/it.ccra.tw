"""回歸題（2026-12-28 繁英姊）：地址欄只寫到區、縣市與郵遞區號在另外兩欄時，同名區（中正區、東區、西區）要靠旁欄判對。
全用假地址。用法：python3 tests/test_citycol.py <tools 所在的 addr-tool 根目錄>
修正前：中正區／東區／西區三列 zip 空白、大安區那列被判成苗栗泰安 → 失敗。"""
import os, sys, subprocess, tempfile, shutil
import openpyxl
root = os.path.abspath(sys.argv[1])
tmp = tempfile.mkdtemp(prefix='citycol_')
try:
    os.makedirs(os.path.join(tmp, 'data'))
    wb = openpyxl.Workbook(); ws = wb.active; ws.title = 't'
    ws.append(['收據編號', '捐贈抬頭', '郵遞區號', '地址縣市', '地址'])
    rows = [('A1', '測試甲', '100', '台北市', '中正區忠孝西路一段1號', '100', '臺北市中正區'),
            ('A2', '測試乙', '701', '台南市', '東區大學路1號', '701', '臺南市東區'),
            ('A3', '測試丙', '600', '嘉義市', '西區中山路1號', '600', '嘉義市西區'),
            ('A4', '測試丁', '106', '台北市', '大安區新生南路三段1號', '106', '臺北市大安區'),
            ('A5', '測試戊', '', '', '新北市板橋區文化路一段1號', '220', '新北市板橋區')]
    for r in rows: ws.append(list(r[:5]))
    wb.save(os.path.join(tmp, 'data', 'a.xlsx'))
    env = dict(os.environ, ADDR_DATA=os.path.join(tmp, 'data'), ADDR_REPORT=os.path.join(tmp, 'report'))
    subprocess.run(['python3', os.path.join(root, 'tools', 'build.py')], cwd=root, env=env, check=True, capture_output=True)
    out = openpyxl.load_workbook(os.path.join(tmp, 'report', 'a_地址整理.xlsx'), read_only=True).worksheets[0]
    got = list(out.iter_rows(values_only=True)); h = got[0]; got = [dict(zip(h, x)) for x in got[1:]]
    bad = 0
    for r, g in zip(rows, got):
        ok = str(g['zip'] or '')[:3] == r[5] and g['city'] == r[6]
        print('OK ' if ok else 'NG ', r[0], g['zip'], g['city'])
        bad += not ok
    print('失敗', bad); sys.exit(1 if bad else 0)
finally:
    shutil.rmtree(tmp, ignore_errors=True)
