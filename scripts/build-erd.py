#!/usr/bin/env python3
"""Builds docs/erd/AutoBattery-v2-ERD.drawio from database/sql/mysql/*.sql, in the team's ERD format:

  L0      the whole business on one page (for the A1 poster), with the module legend and business rules
  L1.1-5  one page per system, with the tables it uses from other systems

Columns, types and keys come from the generated SQL, so the ERD always matches the database.
Relationship names and cardinalities are listed in RELATIONSHIPS below.

    python3 scripts/build-erd.py
"""
import html
import os
import re
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from route import Router  # noqa: E402

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))

SYSTEMS = [  # key, label, database, header colour, light fill, tables
    ('hq', 'HQ', 'PostgreSQL', '#E53935', '#FDECEA', ['locations', 'users']),
    ('procurement', 'Procurement', 'SQL Server', '#FB8C00', '#FFF3E0', ['suppliers', 'purchase_orders', 'purchase_order_lines', 'receipts']),
    ('inventory', 'Inventory', 'MySQL', '#FDD835', '#FFFDE7', ['products', 'transfers', 'transfer_lines', 'stock_balances', 'stock_movements']),
    ('sales', 'Sales', 'MySQL', '#43A047', '#E8F5E9', ['customers', 'vehicles', 'invoices', 'invoice_items', 'payments', 'warranties']),
    ('accounting', 'Accounting', 'PostgreSQL', '#1E88E5', '#E3F2FD', ['supplier_bills', 'supplier_payments', 'operating_expenses']),
]

# Columns a reference column (*_ref) points to, in another system's database.
CROSS_REFS = {
    ('purchase_orders', 'location_ref'): 'locations',
    ('purchase_order_lines', 'product_ref'): 'products',
    ('stock_balances', 'location_ref'): 'locations',
    ('stock_movements', 'location_ref'): 'locations',
    ('transfers', 'source_location_ref'): 'locations',
    ('transfers', 'destination_location_ref'): 'locations',
    ('invoices', 'location_ref'): 'locations',
    ('invoice_items', 'product_ref'): 'products',
    ('supplier_bills', 'supplier_ref'): 'suppliers',
    ('supplier_bills', 'receipt_ref'): 'receipts',
    ('operating_expenses', 'location_ref'): 'locations',
}

# (id, parent, parent cardinality, child, child FK column, child cardinality, verb read parent -> child, business rule)
RELATIONSHIPS = [
    ('R1', 'locations', '0..1', 'users', 'location_id', '0..*', 'employs',
     'A location employs zero or more staff users. A user works at no more than one location (HQ admins may have none).'),
    ('R2', 'suppliers', '1', 'purchase_orders', 'supplier_id', '0..*', 'receives',
     'A supplier receives zero or more purchase orders. Each purchase order is sent to exactly one supplier.'),
    ('R3', 'locations', '1', 'purchase_orders', 'location_ref', '0..*', 'places',
     'A location places zero or more purchase orders. Each purchase order is for exactly one location, where the goods are delivered.'),
    ('R4', 'purchase_orders', '1', 'purchase_order_lines', 'purchase_order_id', '1..*', 'contains',
     'A purchase order contains one or more lines. Each line belongs to exactly one purchase order. A product appears at most once per order.'),
    ('R5', 'products', '1', 'purchase_order_lines', 'product_ref', '0..*', 'is ordered on',
     'A product is ordered on zero or more purchase order lines. Each line orders exactly one product.'),
    ('R6', 'purchase_orders', '1', 'receipts', 'purchase_order_id', '0..*', 'is delivered by',
     'A purchase order is delivered by zero or more receipts (deliveries may be partial). Each receipt belongs to exactly one purchase order.'),
    ('R7', 'products', '1', 'stock_balances', 'product_id', '0..*', 'is stocked as',
     'A product is stocked as zero or more stock balances, one per location. A location has at most one balance per product.'),
    ('R8', 'locations', '1', 'stock_balances', 'location_ref', '0..*', 'holds',
     'A location holds zero or more stock balances. Each balance is for exactly one location.'),
    ('R9', 'products', '1', 'stock_movements', 'product_id', '0..*', 'is moved by',
     'A product is moved by zero or more stock movements. Each movement changes the stock of exactly one product.'),
    ('R10', 'locations', '1', 'stock_movements', 'location_ref', '0..*', 'records',
     'A location records zero or more stock movements. Each movement happens at exactly one location. Stock is only changed through a movement.'),
    ('R11', 'transfers', '0..1', 'stock_movements', 'transfer_id', '0..*', 'creates',
     'A transfer creates zero or more stock movements (out at the source, in at the destination). A movement comes from at most one transfer.'),
    ('R12', 'transfers', '1', 'transfer_lines', 'transfer_id', '1..*', 'contains',
     'A transfer contains one or more lines. Each line belongs to exactly one transfer. A product appears at most once per transfer.'),
    ('R13', 'products', '1', 'transfer_lines', 'product_id', '0..*', 'is listed on',
     'A product is listed on zero or more transfer lines. Each line moves exactly one product.'),
    ('R14', 'locations', '1', 'transfers', 'source_location_ref', '0..*', 'sends',
     'A location sends zero or more transfers. Each transfer has exactly one source location.'),
    ('R15', 'locations', '1', 'transfers', 'destination_location_ref', '0..*', 'receives',
     'A location receives zero or more transfers. Each transfer has exactly one destination, different from its source.'),
    ('R16', 'customers', '1', 'vehicles', 'customer_id', '0..*', 'owns',
     'A customer owns zero or more vehicles. Each vehicle belongs to exactly one customer. A plate number is registered once.'),
    ('R17', 'customers', '1', 'invoices', 'customer_id', '0..*', 'is billed on',
     'A customer is billed on zero or more invoices. Each invoice is for exactly one customer.'),
    ('R18', 'vehicles', '0..1', 'invoices', 'vehicle_id', '0..*', 'is serviced on',
     'A vehicle is serviced on zero or more invoices. An invoice is for at most one vehicle (none for a counter sale).'),
    ('R19', 'locations', '1', 'invoices', 'location_ref', '0..*', 'issues',
     'A location (branch) issues zero or more invoices. Each invoice is issued by exactly one location.'),
    ('R20', 'invoices', '1', 'invoice_items', 'invoice_id', '1..*', 'contains',
     'An invoice contains one or more items. Each item belongs to exactly one invoice.'),
    ('R21', 'products', '1', 'invoice_items', 'product_ref', '0..*', 'is sold as',
     'A product is sold as zero or more invoice items. Each item sells exactly one product. Selling it creates a stock movement.'),
    ('R22', 'warranties', '0..1', 'invoice_items', 'warranty_id', '0..*', 'covers',
     'A warranty plan covers zero or more invoice items. An item has at most one warranty.'),
    ('R23', 'invoices', '1', 'payments', 'invoice_id', '0..*', 'is settled by',
     'An invoice is settled by zero or more payments. Each payment is for exactly one invoice. Payments cannot exceed the net total.'),
    ('R24', 'suppliers', '1', 'supplier_bills', 'supplier_ref', '0..*', 'sends',
     'A supplier sends zero or more bills. Each bill is from exactly one supplier. A bill number is unique per supplier.'),
    ('R25', 'receipts', '0..1', 'supplier_bills', 'receipt_ref', '0..*', 'is billed on',
     'A receipt is billed on zero or more supplier bills (normally one). A bill is for at most one receipt.'),
    ('R26', 'supplier_bills', '1', 'supplier_payments', 'supplier_bill_id', '0..*', 'is paid by',
     'A supplier bill is paid by zero or more payments. Each payment pays exactly one bill. Payments cannot exceed the bill amount.'),
    ('R27', 'locations', '1', 'operating_expenses', 'location_ref', '0..*', 'incurs',
     'A location incurs zero or more operating expenses. Each expense belongs to exactly one location and is approved before it counts.'),
]

HIDDEN = {'created_at', 'updated_at', 'remember_token', 'email_verified_at', 'source_version', 'version', 'password'}


MODULES = {  # legend: module name and team member, as on the team's earlier ERD
    'hq': ('HQ Module', 'Idris'), 'procurement': ('Procurement Module', 'Huda'), 'inventory': ('Inventory Module', 'Aisyah'),
    'sales': ('Sales Module', 'Hazwani'), 'accounting': ('Accounting Module', 'Fares'),
}

ROW = 30          # row height, as in the team's ERD
KEY_W = 30        # PK / FK / EXT column

# Table positions on the L0 page.
L0 = {
    'suppliers': (60, 340), 'purchase_orders': (360, 340), 'purchase_order_lines': (660, 340), 'receipts': (360, 760),
    'locations': (1160, 340), 'users': (1160, 640),
    'supplier_bills': (1760, 340), 'supplier_payments': (2060, 340), 'operating_expenses': (1760, 760),
    'products': (60, 1320), 'transfer_lines': (60, 1720), 'transfers': (360, 1320), 'stock_balances': (660, 1320), 'stock_movements': (660, 1620),
    'customers': (1160, 1320), 'vehicles': (1160, 1660), 'invoices': (1460, 1320), 'payments': (1460, 1900),
    'invoice_items': (1760, 1320), 'warranties': (2060, 1320),
}

# L1 pages: (page name, title, {table: (x, y)}). Tables of other systems are drawn too, joined by dashed lines.
L1 = [
    ('L1.1 ERD - HQ', 'HQ', {'locations': (60, 150), 'users': (420, 150)}),
    ('L1.2 ERD - Procurement', 'PROCUREMENT', {
        'suppliers': (60, 150), 'purchase_orders': (360, 150), 'purchase_order_lines': (660, 150), 'receipts': (360, 560),
        'locations': (60, 560), 'products': (960, 150)}),
    ('L1.3 ERD - Inventory', 'INVENTORY', {
        'products': (60, 150), 'transfer_lines': (360, 150), 'transfers': (660, 150), 'stock_balances': (360, 500),
        'stock_movements': (960, 150), 'locations': (1260, 150)}),
    ('L1.4 ERD - Sales', 'SALES', {
        'customers': (60, 150), 'vehicles': (60, 470), 'invoices': (360, 150), 'invoice_items': (660, 150),
        'warranties': (960, 150), 'payments': (360, 720), 'locations': (660, 600), 'products': (960, 500)}),
    ('L1.5 ERD - Accounting', 'ACCOUNTING', {
        'suppliers': (60, 150), 'receipts': (60, 520), 'supplier_bills': (380, 150), 'supplier_payments': (700, 150),
        'operating_expenses': (700, 480), 'locations': (380, 620)}),
]

ENTITY = {'warranties': 'WARRANTY', 'users': 'USER'}
START = {'1': 'ERmandOne', '0..1': 'ERzeroToOne'}
END = {'0..*': 'ERzeroToMany', '1..*': 'ERoneToMany', '1': 'ERmandOne', '0..1': 'ERzeroToOne'}

TABLE_STYLE = ('shape=table;startSize=30;container=1;collapsible=1;childLayout=tableLayout;fixedRows=1;rowLines=0;fontStyle=1;align=center;'
               'resizeLast=1;html=1;swimlaneFillColor=none;fillStyle=solid;fillColor={colour};gradientColor=none;')
ROW_STYLE = ('shape=tableRow;horizontal=0;startSize=0;swimlaneHead=0;swimlaneBody=0;fillColor=none;collapsible=0;dropTarget=0;'
             'points=[[0,0.5],[1,0.5]];portConstraint=eastwest;top=0;left=0;right=0;bottom={bottom};')
KEY_STYLE = 'shape=partialRectangle;connectable=0;fillColor=none;top=0;left=0;bottom=0;right=0;{bold}overflow=hidden;whiteSpace=wrap;html=1;'
NAME_STYLE = 'shape=partialRectangle;connectable=0;fillColor=none;top=0;left=0;bottom=0;right=0;align=left;spacingLeft=6;{pk}overflow=hidden;whiteSpace=wrap;html=1;'
EDGE_STYLE = ('html=1;endArrow={end};endFill={fill};startArrow={start};startFill=0;{dashed}edgeStyle=orthogonalEdgeStyle;rounded=0;orthogonalLoop=1;'
              'jettySize=auto;jumpStyle=arc;jumpSize=8;strokeColor=#333333;strokeWidth=1.2;fontSize=11;fontColor=#000000;labelBackgroundColor=#FFFFFF;'
              'exitX={ex};exitY={ey};exitDx=0;exitDy=0;exitPerimeter=0;entryX={nx};entryY={ny};entryDx=0;entryDy=0;entryPerimeter=0;')
SIDE = {'left': (0, None, 'left'), 'right': (1, None, 'right'), 'top': (None, 0, 'up'), 'bottom': (None, 1, 'down')}
INTO = {'left': 'right', 'right': 'left', 'top': 'down', 'bottom': 'up'}
TEXT = 'text;html=1;align=left;verticalAlign={valign};whiteSpace=wrap;fontSize={size};fontStyle={bold};fontColor=#000000;'


def parse_mysql():
    """table -> {'cols': [(name, type, nullable)], 'fks': {col: table}, 'uniques': [[cols]]}"""
    out = {}
    for system, _, _, _, _, mine in SYSTEMS:
        sql = open(os.path.join(ROOT, 'database/sql/mysql', system + '.sql')).read()
        # Every database has its own login table; only read this system's business tables.
        sql = '\n'.join(line for line in sql.splitlines() if re.match(r'(create|alter) table `(' + '|'.join(mine) + ')`', line))
        for m in re.finditer(r'create table `(\w+)` \((.*)\) default character set', sql):
            cols = []
            for c in re.finditer(r'`(\w+)` ((?:enum\([^)]*\))|[\w]+(?:\(\d+(?:, ?\d+)?\))?(?: unsigned)?)( not null| null)?', m.group(2)):
                cols.append((c.group(1), c.group(2), (c.group(3) or '').strip() != 'not null'))
            out[m.group(1)] = {'cols': cols, 'fks': {}, 'uniques': []}
        for m in re.finditer(r'alter table `(\w+)` add constraint `\w+` foreign key \(`(\w+)`\) references `(\w+)`', sql):
            out[m.group(1)]['fks'][m.group(2)] = m.group(3)
        for m in re.finditer(r'alter table `(\w+)` add unique `\w+`\(([^)]*)\)', sql):
            out[m.group(1)]['uniques'].append(re.findall(r'`(\w+)`', m.group(2)))
        for m in re.finditer(r'alter table `(\w+)` add `(\w+)` (char\(36\)|varchar\(\d+\)|tinyint\(1\)|enum\([^)]*\))( not null| null)?', sql):
            if m.group(1) in out and m.group(2) not in [c[0] for c in out[m.group(1)]['cols']]:
                out[m.group(1)]['cols'].append((m.group(2), m.group(3), (m.group(4) or '').strip() != 'not null'))
    return out


def esc(s):
    return html.escape(s, quote=True)


def system_of(table):
    return next(key for key, _, _, _, _, tables in SYSTEMS if table in tables)


def colour_of(table):
    return next(colour for _, _, _, colour, _, tables in SYSTEMS if table in tables)


def entity(table):
    return ENTITY.get(table, table[:-1].upper() if table.endswith('s') else table.upper())


def columns(schema, table):
    """(key label, column name) in the order of the table, without bookkeeping columns."""
    fks = schema[table]['fks']
    out = []
    for name, _type, _null in schema[table]['cols']:
        if name in HIDDEN:
            continue
        key = 'PK' if name == 'id' else 'FK' if name in fks else 'EXT' if (table, name) in CROSS_REFS else ''
        out.append((key, name))
    return out


def width_of(cols):
    return KEY_W + max(150, max(int(len(n) * 7.4) + 14 for _, n in cols))


class Page:
    def __init__(self, name):
        self.name, self.cells, self.n = name, [], 0
        self.rows = {}      # (table, column) -> (row cell id, y of the row's middle)
        self.boxes = {}     # table -> (x, y, w, h)
        self.walls = []     # every box lines must stay off: tables, text, legend
        self.edges = []     # lines to route once every box is placed
        self.labels = []    # where line labels were put

    def nid(self):
        self.n += 1
        return f'{re.sub(r"[^A-Za-z0-9]", "", self.name)}-{self.n}'

    def text(self, value, x, y, w, h, size=13, bold=1, valign='middle'):
        self.walls.append((x, y, w, h))
        self.cells.append(f'<mxCell id="{self.nid()}" value="{esc(value)}" style="{TEXT.format(size=size, bold=bold, valign=valign)}" vertex="1" parent="1">'
                          f'<mxGeometry x="{x}" y="{y}" width="{w}" height="{h}" as="geometry"/></mxCell>')

    def swatch(self, colour, x, y):
        self.walls.append((x, y, 36, 24))
        self.cells.append(f'<mxCell id="{self.nid()}" value="" style="rounded=0;whiteSpace=wrap;html=1;fillColor={colour};strokeColor=#333333;" vertex="1" parent="1">'
                          f'<mxGeometry x="{x}" y="{y}" width="36" height="24" as="geometry"/></mxCell>')

    def table(self, schema, table, x, y):
        cols = columns(schema, table)
        w = width_of(cols)
        h = ROW * (len(cols) + 1)
        tid = self.nid()
        self.boxes[table] = (x, y, w, h)
        self.walls.append((x, y, w, h))
        self.cells.append(f'<mxCell id="{tid}" value="{entity(table)}" style="{TABLE_STYLE.format(colour=colour_of(table))}" vertex="1" parent="1">'
                          f'<mxGeometry x="{x}" y="{y}" width="{w}" height="{h}" as="geometry"/></mxCell>')
        for i, (key, name) in enumerate(cols):
            rid = self.nid()
            self.rows[(table, name)] = (rid, y + ROW * (i + 1) + ROW // 2)
            self.cells.append(f'<mxCell id="{rid}" value="" style="{ROW_STYLE.format(bottom=1 if key == "PK" else 0)}" vertex="1" parent="{tid}">'
                              f'<mxGeometry y="{ROW * (i + 1)}" width="{w}" height="{ROW}" as="geometry"/></mxCell>')
            self.cells.append(f'<mxCell id="{self.nid()}" value="{key}" style="{KEY_STYLE.format(bold="fontStyle=1;" if key else "editable=1;")}" vertex="1" parent="{rid}">'
                              f'<mxGeometry width="{KEY_W}" height="{ROW}" as="geometry"/></mxCell>')
            self.cells.append(f'<mxCell id="{self.nid()}" value="{esc(name)}" style="{NAME_STYLE.format(pk="fontStyle=5;" if key == "PK" else "")}" vertex="1" parent="{rid}">'
                              f'<mxGeometry x="{KEY_W}" width="{w - KEY_W}" height="{ROW}" as="geometry"/></mxCell>')

    def relationship(self, rel):
        rid, parent, pcard, child, col, ccard, verb, _rule = rel
        if parent not in self.boxes or child not in self.boxes:
            return False
        src_id, src_y = self.rows[(parent, 'id')]
        tgt_id, tgt_y = self.rows[(child, col)]
        px, _, pw, _ = self.boxes[parent]
        cx, _, cw, _ = self.boxes[child]
        # A row can be joined on its left or right end: the router tries all four and keeps the shortest clear way.
        options = [((px if a == 'left' else px + pw, src_y), a, (cx if b == 'left' else cx + cw, tgt_y), b)
                   for a in ('left', 'right') for b in ('left', 'right')]
        self.edges.append({
            'source': src_id, 'target': tgt_id, 'options': options, 'label': f'{rid}: {verb}',
            'start': START[pcard], 'end': END[ccard], 'fill': 0, 'dashed': system_of(parent) != system_of(child),
            'src_box': (px, 0, pw, 1), 'tgt_box': (cx, 0, cw, 1), 'row_ports': True,
        })
        return True

    def flow(self, src, src_side, tgt, tgt_side, label, both=False):
        """A DFD data flow between two boxes added with box(); ports are spread along each side later."""
        self.edges.append({'source': src, 'target': tgt, 'src_side': src_side, 'tgt_side': tgt_side, 'label': label,
                           'start': 'classic' if both else 'none', 'end': 'classic', 'fill': 1, 'dashed': False})

    def box(self, key, value, style, x, y, w, h, children=''):
        """A DFD shape. children: extra cells inside it (formatted with {id})."""
        self.boxes[key] = (x, y, w, h)
        self.walls.append((x, y, w, h))
        cid = key
        self.cells.append(f'<mxCell id="{cid}" value="{esc(value)}" style="{style}" vertex="1" parent="1">'
                          f'<mxGeometry x="{x}" y="{y}" width="{w}" height="{h}" as="geometry"/></mxCell>' + children.format(id=cid))

    def _dfd_ports(self):
        """Spread the flows on each side of each box evenly, on the routing grid."""
        uses = {}
        for e in self.edges:
            if 'src_side' in e:
                uses.setdefault((e['source'], e['src_side']), []).append((e, 'src'))
                uses.setdefault((e['target'], e['tgt_side']), []).append((e, 'tgt'))
        for (key, side), items in uses.items():
            x, y, w, h = self.boxes[key]
            # Order the ports by where the other end is, so lines do not cross at the box.
            def other(item):
                e, end = item
                ox, oy, ow, oh = self.boxes[e['target'] if end == 'src' else e['source']]
                return (ox + ow / 2) if side in ('top', 'bottom') else (oy + oh / 2)
            items.sort(key=other)
            n = len(items)
            for i, (e, end) in enumerate(items):
                if side in ('left', 'right'):
                    py = y + h * (i + 1) / (n + 1)
                    py = round((py - 5) / 10) * 10 + 5
                    pt = (x if side == 'left' else x + w, py)
                else:
                    px = x + w * (i + 1) / (n + 1)
                    px = round(px / 10) * 10
                    pt = (px, y if side == 'top' else y + h)
                e[end + '_pt'] = pt

    def route(self, width, height):
        """Routes every line around every box, then writes the edges."""
        self._dfd_ports()
        router = Router(self.walls, width, height)
        def length(e):
            if 'options' in e:
                (a, _, b, _) = e['options'][0]
            else:
                a, b = e['src_pt'], e['tgt_pt']
            return abs(a[0] - b[0]) + abs(a[1] - b[1])
        for e in sorted(self.edges, key=length):
            if 'options' in e:
                tries = e['options']
            else:
                tries = [(e['src_pt'], e['src_side'], e['tgt_pt'], e['tgt_side'])]
            best = (float('inf'), None, None)
            for start, a, end, b in tries:
                cost, path = router.route(start, SIDE[a][2], end, INTO[b])
                if cost < best[0]:
                    best = (cost, path, (start, a, end, b))
            cost, path, choice = best
            if path is None:
                raise SystemExit(f'{self.name}: no clear way for {e["label"]}')
            router.commit(path)
            start, a, end, b = choice
            points = Router.corners(start, path, end)
            self._edge(e, start, a, end, b, points)

    def _edge(self, e, start, a, end, b, points):
        def frac(pt, key, side):
            x, y, w, h = self.boxes[key] if key in self.boxes else (0, 0, 1, 1)
            fx, fy, _ = SIDE[side]
            return (fx if fx is not None else round((pt[0] - x) / w, 4)), (fy if fy is not None else round((pt[1] - y) / h, 4))
        if e.get('row_ports'):
            ex, ey, nx, ny = (0 if a == 'left' else 1), 0.5, (0 if b == 'left' else 1), 0.5
        else:
            (ex, ey), (nx, ny) = frac(start, e['source'], a), frac(end, e['target'], b)
        style = EDGE_STYLE.format(start=e['start'], end=e['end'], fill=e['fill'], dashed='dashed=1;' if e['dashed'] else '',
                                  ex=ex, ey=ey, nx=nx, ny=ny)
        # Put the label where its box touches no table, shape or other label, as near the middle of the line as possible.
        pts = [start] + points + [end]
        segs = list(zip(pts, pts[1:]))
        total = sum(abs(p[0] - q[0]) + abs(p[1] - q[1]) for p, q in segs) or 1
        lw, lh = len(e['label']) * 6.2 + 10, 18
        def clear(cx, cy):
            box = (cx - lw / 2 - 4, cy - lh / 2 - 4, lw + 8, lh + 8)
            return not any(box[0] < x + w and x < box[0] + box[2] and box[1] < y + h and y < box[1] + box[3]
                           for x, y, w, h in self.walls + self.labels)
        spots, run = [], 0
        for p, q in segs:
            n = abs(p[0] - q[0]) + abs(p[1] - q[1])
            for t in range(0, int(n) + 1, 5):
                cx = p[0] + (q[0] - p[0]) * t / (n or 1)
                cy = p[1] + (q[1] - p[1]) * t / (n or 1)
                spots.append((abs(run + t - total / 2), run + t, cx, cy))
            run += n
        spots.sort()
        at, cx, cy = next(((d, cx, cy) for _, d, cx, cy in spots if clear(cx, cy)), (total / 2, None, None))
        if cx is None:
            print(f'  note: {self.name}: no clear place for the label {e["label"]!r}')
        else:
            self.labels.append((cx - lw / 2, cy - lh / 2, lw, lh))
        rel = round(at / total * 2 - 1, 4)
        arr = ''.join(f'<mxPoint x="{x}" y="{y}"/>' for x, y in points)
        self.cells.append(f'<mxCell id="{self.nid()}" value="{esc(e["label"])}" style="{style}" edge="1" parent="1" '
                          f'source="{e["source"]}" target="{e["target"]}">'
                          f'<mxGeometry x="{rel}" relative="1" as="geometry"><mxPoint as="offset"/>'
                          f'<Array as="points">{arr}</Array></mxGeometry></mxCell>')

    def rules(self, rels, x, y, w):
        lines = [f'<b>{r[0]}</b> {entity(r[1])} <i>{esc(r[6])}</i> {entity(r[3])}: {esc(r[7])}' for r in rels]
        h = 24 + 21 * len(lines)
        self.walls.append((x, y, w, h))
        self.cells.append(f'<mxCell id="{self.nid()}" value="{esc("<b>Business rules</b><br>" + "<br>".join(lines))}" '
                          f'style="text;html=1;align=left;verticalAlign=top;whiteSpace=wrap;fontSize=12;fontColor=#000000;spacing=8;strokeColor=#999999;fillColor=#FFFFFF;" vertex="1" parent="1">'
                          f'<mxGeometry x="{x}" y="{y}" width="{w}" height="{h}" as="geometry"/></mxCell>')
        return h

    def xml(self, width, height):
        body = '\n'.join(self.cells)
        return (f'  <diagram id="{re.sub(r"[^A-Za-z0-9]", "", self.name)}" name="{esc(self.name)}">\n'
                f'    <mxGraphModel dx="1400" dy="900" grid="1" gridSize="10" guides="1" tooltips="1" connect="1" arrows="1" fold="1" page="1" '
                f'pageScale="1" pageWidth="{width}" pageHeight="{height}" math="0" shadow="0">\n'
                f'      <root>\n<mxCell id="0"/>\n<mxCell id="1" parent="0"/>\n{body}\n      </root>\n    </mxGraphModel>\n  </diagram>')

    def extent(self):
        return max(x + w for x, _, w, _ in self.boxes.values()), max(y + h for _, y, _, h in self.boxes.values())


def legend(page, x, y):
    for i, (key, _label, db, colour, _light, tables) in enumerate(SYSTEMS):
        name, member = MODULES[key]
        page.swatch(colour, x, y + 34 * i + 3)
        page.text(f':{name} ({db}, {len(tables)} tables)', x + 46, y + 34 * i, 380, 30)
        page.text(f'({member})', x + 440, y + 34 * i, 120, 30)
    page.text('PK primary key · FK foreign key (same database) · EXT reference to another system\'s database. '
              'Solid line: foreign key inside one database. Dashed line: reference across systems, kept in step by the data link.',
              x + 600, y, 900, 64, size=12, bold=0, valign='top')


PROCESS = ('swimlane;childLayout=stackLayout;horizontal=1;startSize=50;horizontalStack=0;rounded=1;fontSize=14;fontStyle=0;strokeWidth=2;'
           'resizeParent=0;resizeLast=1;shadow=0;dashed=0;align=center;arcSize=4;whiteSpace=wrap;html=1;fillColor={colour};')
PROCESS_TEXT = ('<mxCell id="{{id}}-t" value="{text}" style="align=center;strokeColor=none;fillColor=none;spacingLeft=4;spacingRight=4;fontSize=12;'
                'verticalAlign=top;rotatable=0;part=1;html=1;whiteSpace=wrap;" vertex="1" parent="{{id}}">'
                '<mxGeometry y="50" width="200" height="70" as="geometry"/></mxCell>')
EXTERNAL = 'rounded=1;whiteSpace=wrap;html=1;roundedPerimeter=1;fontStyle=1;'
STORE = 'swimlane;horizontal=0;whiteSpace=wrap;html=1;startSize=34;'
STORE_TEXT = ('<mxCell id="{{id}}-t" value="{text}" style="text;html=1;whiteSpace=wrap;strokeColor=none;fillColor=none;align=center;'
              'verticalAlign=middle;rounded=0;" vertex="1" parent="{{id}}"><mxGeometry x="34" y="5" width="206" height="30" as="geometry"/></mxCell>')


def dfd():
    """Level 1 DFD: the five processes (one per system), their data stores, the people outside, and the data link flows."""
    page = Page('DFD')
    page.text('AUTOBATTERY — DATA FLOW DIAGRAM (LEVEL 1)', 60, 20, 1800, 60, size=34)
    page.text('Rounded box: external entity · Numbered box: process (one per system) · Open box: data store (each system\'s own database) · '
              'Arrow: data flow. Flows between processes travel through the data link.', 60, 80, 1800, 30, size=12, bold=0)
    names = {'hq': 'HQ Module', 'procurement': 'Procurement Module', 'inventory': 'Inventory Module', 'sales': 'Sales Module', 'accounting': 'Accounting Module'}
    for i, (key, label, db, colour, light, _tables) in enumerate(SYSTEMS):
        y = 200 + 280 * i
        page.box(f'p{i + 1}', f'{i + 1}.0', PROCESS.format(colour=light), 760, y, 200, 120, PROCESS_TEXT.format(text=esc(names[key])))
        page.box(f'd{i + 1}', f'D{i + 1}', STORE, 1240, y + 40, 240, 40, STORE_TEXT.format(text=esc(f'{label} Database ({db})')))
        page.flow(f'p{i + 1}', 'right', f'd{i + 1}', 'left', 'stored / read', both=True)
    ext = lambda key, text, x, y, h=60: page.box(key, text, EXTERNAL, x, y, 150, h)
    ext('supplier', 'Supplier', 200, 490)
    ext('customer', 'Customer', 200, 1050)
    ext('management', 'HQ Management', 1780, 230)
    ext('storekeeper', 'Storekeeper', 1780, 560, 200)
    ext('cashier', 'Cashier (branch)', 1780, 1050)
    ext('accountant', 'Accountant', 1780, 1330)
    f = page.flow
    f('supplier', 'right', 'p2', 'left', 'Delivery note & supplier invoice')
    f('p2', 'left', 'supplier', 'right', 'Purchase order')
    f('customer', 'right', 'p4', 'left', 'Battery request, vehicle & payment')
    f('p4', 'left', 'customer', 'right', 'Invoice, receipt & warranty')
    f('management', 'left', 'p1', 'right', 'Locations & staff accounts')
    f('p1', 'right', 'management', 'left', 'Live figures & charts')
    f('storekeeper', 'left', 'p2', 'right', 'Goods counted on delivery')
    f('storekeeper', 'left', 'p3', 'right', 'Transfers & stock counts')
    f('p3', 'right', 'storekeeper', 'left', 'Stock levels & low stock')
    f('cashier', 'left', 'p4', 'right', 'Sale entry')
    f('accountant', 'left', 'p5', 'right', 'Bills, payments & expenses')
    f('p5', 'right', 'accountant', 'left', 'Amounts owed & running costs')
    # The data link between the systems.
    # HQ sends locations and staff to every system; each system sends back its summaries and report figures.
    for i in (2, 3, 4, 5):
        f('p1', 'left', f'p{i}', 'left', 'Locations & staff ⇄ summaries', both=True)
    f('p3', 'top', 'p2', 'bottom', 'Products & prices')
    f('p3', 'bottom', 'p4', 'top', 'Products, prices & stock on hand')
    f('p2', 'bottom', 'p3', 'top', 'Goods received')
    f('p4', 'top', 'p3', 'bottom', 'Invoice issued / cancelled')
    f('p2', 'left', 'p5', 'left', 'Goods received & suppliers')
    size = (2060, 1700)
    page.route(*size)
    return page, *size


def spread(layout, factor=1.25):
    """More room between table columns, so every line has space for its label."""
    return {t: (round((60 + (x - 60) * factor) / 10) * 10, y) for t, (x, y) in layout.items()}


def main():
    schema = parse_mysql()
    assert set(L0) == {t for *_, tables in SYSTEMS for t in tables}, 'every business table needs a place on L0'
    pages = []

    page = Page('L0 AutoBattery - Business ERD')
    page.text('AUTOBATTERY — BUSINESS ERD', 60, 20, 2400, 60, size=34)
    legend(page, 60, 110)
    for table, (x, y) in spread(L0).items():
        page.table(schema, table, x, y)
    for rel in RELATIONSHIPS:
        page.relationship(rel)
    right, bottom = page.extent()
    page.rules(RELATIONSHIPS, right + 100, 340, 900)
    size = (right + 1060, max(bottom, 340 + 24 + 21 * len(RELATIONSHIPS)) + 80)
    page.route(*size)
    pages.append((page, *size))

    for name, title, layout in L1:
        page = Page(name)
        page.text(title, 60, 30, 1200, 60, size=28)
        for table, (x, y) in spread(layout).items():
            page.table(schema, table, x, y)
        drawn = [rel for rel in RELATIONSHIPS if page.relationship(rel)]
        right, bottom = page.extent()
        h = page.rules(drawn, 60, bottom + 60, max(900, right - 60))
        size = (right + 120, bottom + 60 + h + 60)
        page.route(*size)
        pages.append((page, *size))

    pages.insert(0, dfd())

    out = os.path.join(ROOT, 'docs/erd/AutoBattery-v2-ERD.drawio')
    with open(out, 'w') as f:
        f.write(f'<mxfile host="app.diagrams.net" compressed="false" pages="{len(pages)}">\n')
        f.write('\n'.join(p.xml(w, h) for p, w, h in pages))
        f.write('\n</mxfile>\n')
    tables = len(L0)
    print(f'{out}: {len(pages)} pages, {tables} tables, {len(RELATIONSHIPS)} relationships on L0')
    for p, w, h in pages:
        print(f'  {p.name}: {len(p.boxes)} tables, page {w}x{h}')


if __name__ == '__main__':
    main()
