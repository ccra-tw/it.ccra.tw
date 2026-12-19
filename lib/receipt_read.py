# -*- coding: utf-8 -*-
"""物資捐贈收據系統：讀「地址整理」後的名單 xlsx，輸出 JSON 給 PHP 匯入（GitHub #21）。

用法：python3 receipt_read.py <檔案.xlsx> [工作表名] [--prep-city | --prepped]
  --prep-city：有獨立縣市欄時，把縣市補進該檔的地址欄後存回（給地址整理用的暫存工作檔），只印 {"sheet","prepped"}
  --prepped：讀的是本次 --prep-city 後再經地址整理的報表，才採用「縣市待確認」欄；
             沒帶時一律忽略檔案裡的同名欄（使用者原檔可能自帶空白或過期的），縣市照常重算
輸出（stdout，UTF-8 JSON）：
  {"sheets":[...], "sheet":"全部訂單", "header_row":1, "columns":[原欄名...],
   "mapping":{"name":"收件人", ...}, "missing":[對不到的必要欄], "rows":[{...}, ...]}
規則（業務單位 11/11 建置說明「匯入規格」）：
  ・標題列不一定在第一列：前 30 列裡找對到最多欄名的一列
  ・依欄名對應、不依順序；姓名依「收件人姓名→收件人→訂購人」優先
  ・姓名與地址都空白的列略過（清單最後的合計列因此不會進來）
  ・有「全部訂單」工作表就用它（ibon 檔另有「補印」「收據」兩張是子集合）
🔴 名單含捐物人個資：本程式只讀檔、輸出到 stdout，不寫任何檔案或紀錄。
"""
import json, re, sys
from openpyxl import load_workbook

CITY_NOTE_COL = '縣市待確認'   # --prep-city 新增的欄（只在暫存工作檔，不動使用者原檔）
FIELDS = [  # (系統欄位, 認得的欄名依優先順序)
    ('receipt_no', ['收據編號', '收據號碼']),
    ('order_no', ['訂單編號', '平台訂單編號', '系統訂單編號']),
    ('name', ['收件人姓名', '收件人', '訂購人', '捐贈抬頭', '捐贈人']),   # 12/17 DLC 名單沒有收件人欄，用「捐贈抬頭」
    ('mobile', ['收件人聯絡手機', '收件人行動電話', '手機', '電話', '捐贈人電話']),
    ('phone', ['收件人聯絡電話', '收件人電話']),
    ('raw_zip', ['收件人郵遞區號', '送貨郵遞區號', '郵遞區號']),   # 12/17 DLC：郵遞區號獨立一欄
    ('raw_city', ['地址縣市', '縣市']),                              # 12/17 DLC：縣市獨立一欄，地址從區開始
    ('raw_addr', ['收件人地址', '地址', '送貨地點']),
    ('product', ['商品名稱', '產品名稱', '商品', '品名', '捐贈品項', '品項']),   # 12/08 業務單位：企業團體名單的品項欄標題是「捐贈品項」
    ('qty', ['數量', '訂單數量']),
    ('zip', ['zip']), ('city', ['city']), ('address', ['address']),
    ('send', ['收據寄發', '收據索取', '收據']),
    ('check_note', ['檢核說明']),
    ('dup_note', ['重複字']),
    ('city_note', [CITY_NOTE_COL]),     # 12/20：--prep-city 寫進工作檔的縣市待確認說明，經地址整理工具原樣帶到報表（只在 --prepped 時採用）
]
REQUIRED = ['name', 'raw_addr', 'qty']
FALLBACK = {'name': '姓名', 'raw_addr': '地址', 'qty': '數量'}  # 欄名對不到時的關鍵字
NAME_PREFER = ('捐贈人', '收件人')           # 姓名後備：優先取標題明確是捐贈人／收件人的姓名欄
NAME_SKIP = ('義工', '勸募', '經手', '業務')    # 姓名後備：這些是經手人，不是收件人


# 12/08 業務單位：匯入時品項欄裡平台附註「(購買者本人不會收到商品)」自動刪掉（全形、半形括號、括號內外空白都處理）
_NO_SHIP = re.compile(r'\s*[(（]\s*購買者本人不會收到商品\s*[)）]\s*')


def clean_product(s):
    return _NO_SHIP.sub('', s or '').strip()


def norm(v):
    if v is None:
        return ''
    if isinstance(v, float) and v.is_integer():
        v = int(v)
    return str(v).strip()


def map_header(cells):
    cols = [norm(c) for c in cells]
    low = [c.lower() for c in cols]
    mapping = {}
    for key, names in FIELDS:
        for n in names:
            if n.lower() in low:
                mapping[key] = cols[low.index(n.lower())]
                break
    for key, kw in FALLBACK.items():
        if key not in mapping:
            hit = [c for c in cols if kw in c]
            if key == 'name':
                # 12/17 DLC（大沈複審）：只對姓名後備處理經手人角色。
                # 先取標題有「捐贈」或「收件」的姓名欄（例：「義工捐贈人姓名」仍是捐贈人），
                # 沒有才取其餘、但排除經手人欄（例：「愛心勸募義工姓名」）。
                # 12/20 大沈複審：「捐贈經手人姓名」含「捐贈」卻是經手人 → 明確角色欄也要排除經手人字
                donor = [c for c in hit if any(x in c for x in NAME_PREFER) and not any(x in c for x in ('經手', '業務', '勸募'))]
                hit = donor or [c for c in hit if not any(x in c for x in NAME_SKIP)]
            if hit:
                mapping[key] = hit[0]
    return cols, mapping


# 縣市全名（台／臺統一成「台」比對）
CITIES = ['台北市', '新北市', '桃園市', '台中市', '台南市', '高雄市', '基隆市', '新竹市', '嘉義市',
          '新竹縣', '苗栗縣', '彰化縣', '南投縣', '雲林縣', '嘉義縣', '屏東縣', '宜蘭縣', '花蓮縣',
          '台東縣', '澎湖縣', '金門縣', '連江縣']
CITY_NOTE = '地址縣市待確認'


def _t(s):
    return (s or '').replace('臺', '台')


def full_city(v):
    """縣市欄的值 → 縣市全名；只認全名與去掉「市／縣」的簡稱（且只對到一個），其餘回空字串。"""
    v = _t(v).strip()
    if v in CITIES:
        return v
    hits = [c for c in CITIES if c[:-1] == v]
    return hits[0] if len(hits) == 1 else ''


def addr_cities(addr):
    """地址開頭寫的縣市：全名回 [全名]；只寫簡稱（「臺北中正區…」）回簡稱對得到的縣市（新竹→市、縣兩個）；都沒有回 []。"""
    a = _t(addr).strip()
    full = [x for x in CITIES if a.startswith(x)]
    return full or [x for x in CITIES if a.startswith(x[:-1])]


def merge_city(city_col, addr):
    """回傳 (地址, 待確認說明)。補縣市前先辨識地址開頭（全名或簡稱）：
    縣市欄認不得 → 不補、標待確認（地址已有縣市也標，12/20 大沈：「火星」配完整地址不可安靜放過）；
    地址開頭已有縣市 → 與縣市欄相同就不動，不同就不補、標待確認（12/20：「新北市」配「臺北中正區…」原本會補成「新北市臺北中正區」）；
    地址沒有縣市 → 補上。"""
    if not city_col or not addr:
        return addr, ''
    c = full_city(city_col)
    if not c:
        return addr, f'{CITY_NOTE}（縣市欄「{city_col}」無法辨識）'
    head = addr_cities(addr)
    if head:
        if c in head:
            return addr, ''
        return addr, f'{CITY_NOTE}（縣市欄「{city_col}」與地址開頭不同）'
    return c + addr, ''


def pick_header(ws):
    best = (0, None, None, None)
    for i, row in enumerate(ws.iter_rows(min_row=1, max_row=30, values_only=True), start=1):
        cols, mapping = map_header(row)
        if len(mapping) > best[0]:
            best = (len(mapping), i, cols, mapping)
    return best[1], best[2], best[3]


def to_send(v):
    v = norm(v).upper()
    if v in ('Y', 'YES', '是', '要', 'V', '1'):
        return True
    if v in ('N', 'NO', '否', '不要', '0'):
        return False
    return None  # 檔案沒寫：由匯入端決定（預設寄發，交檢核畫面確認）


def to_int(v):
    s = re.sub(r'[,\s]', '', norm(v))
    try:
        return int(float(s)) if s else 0
    except ValueError:
        return None


def prep_city(path, sheet, hr, cols, mapping):
    """12/17 DLC：未整理的檔要先交地址整理工具，而工具只讀「地址」欄。
    有獨立縣市欄時，把縣市補進工作檔的地址欄（就地改寫上傳的暫存工作檔，不動使用者原檔），
    工具才判得出同名區（西區、東區、南區…）是哪個縣市。回傳改了幾格。"""
    if 'raw_city' not in mapping or 'raw_addr' not in mapping:
        return 0
    wb = load_workbook(path)
    wbv = load_workbook(path, data_only=True)
    # 12/20 大沈複審：openpyxl 存檔會丟掉公式的計算快取，重讀時數量變 0。
    # 工作檔是暫存複本，存檔前把所有公式格換成 Excel 存下的計算值（原檔不動）。
    for name in wb.sheetnames:
        for row in wb[name].iter_rows():
            for cell in row:
                if cell.data_type == 'f' or (isinstance(cell.value, str) and cell.value.startswith('=')):
                    cell.value = wbv[name][cell.coordinate].value
    wbv.close()
    ws = wb[sheet]
    # 12/20 大沈三審：原檔可能自帶「縣市待確認」欄（空白、過期，或重複整理留下的），
    # 先全部刪掉，工作檔只留本次寫入的一欄，重讀時才不會因同名欄取到舊的那欄。
    for c in range(ws.max_column, 0, -1):
        if norm(ws.cell(hr, c).value) == CITY_NOTE_COL:
            ws.delete_cols(c)
    hdr = [norm(ws.cell(hr, c).value) for c in range(1, ws.max_column + 1)]
    ci, ai = hdr.index(mapping['raw_city']) + 1, hdr.index(mapping['raw_addr']) + 1
    ni = ws.max_column + 1     # 12/20：待確認說明寫進新欄，地址整理工具原樣帶到報表，重讀時還看得到
    ws.cell(hr, ni).value = CITY_NOTE_COL
    n = 0
    for r in range(hr + 1, ws.max_row + 1):
        a, c = norm(ws.cell(r, ai).value), norm(ws.cell(r, ci).value)
        m, note = merge_city(c, a)
        if m != a:
            ws.cell(r, ai).value = m
            n += 1
        if note:
            ws.cell(r, ni).value = note
    wb.save(path)
    return n


def main():
    path = sys.argv[1]
    prep = '--prep-city' in sys.argv[2:]
    prepped = '--prepped' in sys.argv[2:]
    args = [x for x in sys.argv[2:] if x not in ('--prep-city', '--prepped')]
    want = args[0] if args else ''
    wb = load_workbook(path, read_only=True, data_only=True)
    sheets = wb.sheetnames
    order = [want] if want in sheets else (['全部訂單'] if '全部訂單' in sheets else []) + [s for s in sheets if s != '全部訂單']
    chosen = None
    for s in order:
        hr, cols, mapping = pick_header(wb[s])
        if hr and all(k in mapping for k in ('name', 'raw_addr')):
            chosen = (s, hr, cols, mapping)
            break
    if not chosen:
        s = order[0] if order else ''
        hr, cols, mapping = pick_header(wb[s]) if s else (None, [], {})
        print(json.dumps({'sheets': sheets, 'sheet': s, 'header_row': hr, 'columns': cols or [], 'mapping': mapping or {},
                          'missing': [k for k in REQUIRED if k not in (mapping or {})], 'rows': []}, ensure_ascii=False))
        return
    s, hr, cols, mapping = chosen
    if prep:   # 只改寫工作檔、不輸出資料列（PHP 接著交地址整理，再讀整理後的報表）
        wb.close()
        print(json.dumps({'sheet': s, 'prepped': prep_city(path, s, hr, cols, mapping)}, ensure_ascii=False))
        return
    # 12/20 大沈三審：只有本次整理的報表（--prepped）且同名欄恰好一欄，才採用「縣市待確認」；否則忽略、照常重算
    if not prepped or cols.count(CITY_NOTE_COL) != 1:
        mapping.pop('city_note', None)
    idx = {k: cols.index(v) for k, v in mapping.items()}
    rows = []
    for n, r in enumerate(wb[s].iter_rows(min_row=hr + 1, values_only=True), start=1):
        get = lambda k: norm(r[idx[k]]) if k in idx and idx[k] < len(r) else ''
        if not get('name') and not get('raw_addr'):
            continue
        # 12/17 DLC：縣市在獨立欄，補回地址前面，地址整理才判得出縣市；判不準的標待確認、不硬補
        if 'city_note' in idx:   # 已由 --prep-city 補過縣市（整理後報表）：用工作檔記下的說明，不再重算
            raw_addr, city_note = get('raw_addr'), get('city_note')
        else:
            raw_addr, city_note = merge_city(get('raw_city'), get('raw_addr'))
        note = '；'.join(x for x in (get('check_note'), city_note) if x)
        rows.append({
            'src_row': hr + n, 'receipt_no': get('receipt_no'), 'order_no': get('order_no'), 'name': get('name'),
            'mobile': get('mobile'), 'phone': get('phone'), 'raw_zip': get('raw_zip'), 'raw_addr': raw_addr,
            'product': clean_product(get('product')), 'qty': to_int(r[idx['qty']]) if 'qty' in idx and idx['qty'] < len(r) else None,
            'zip': get('zip'), 'city': get('city'), 'address': get('address'),
            'send': to_send(r[idx['send']]) if 'send' in idx and idx['send'] < len(r) else None,
            'check_note': note, 'dup_note': get('dup_note'),
        })
    print(json.dumps({'sheets': sheets, 'sheet': s, 'header_row': hr, 'columns': cols, 'mapping': mapping,
                      'missing': [k for k in REQUIRED if k not in mapping], 'rows': rows}, ensure_ascii=False))


if __name__ == '__main__':
    main()
