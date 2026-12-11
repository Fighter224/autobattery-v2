#!/usr/bin/env python3
"""Builds docs/erd/AutoBattery-v2-ERD-Clean.drawio: the ERD only (no business rules, no DFD), with nothing overlapping.

Tables, keys and relationships come from build-erd.py. Unlike that version, every line gets its own port on the parent
table and no two lines ever share a path, so lines can only cross at right angles.

    python3 scripts/build-erd-clean.py
"""
import heapq
import importlib.util
import os
import random

HERE = os.path.dirname(os.path.abspath(__file__))
spec = importlib.util.spec_from_file_location('build_erd', os.path.join(HERE, 'build-erd.py'))
erd = importlib.util.module_from_spec(spec)
spec.loader.exec_module(erd)

OUT = os.path.join(erd.ROOT, 'docs/erd/AutoBattery-v2-ERD-Clean.drawio')
G, OFF = 10, 5                    # routing grid; rows sit at y = 5, 15, 25 ...
MARGIN, STUB = 20, 30             # free space around tables; straight part where a line meets a table
BEND, CROSS, NEAR = 8, 45, 5      # routing costs, in grid steps
DIRS = {'L': (-1, 0), 'R': (1, 0), 'U': (0, -1), 'D': (0, 1)}
BACK = {'L': 'R', 'R': 'L', 'U': 'D', 'D': 'U'}
ATTEMPTS = 15                     # line orders tried per page; the one with the cheapest lines is kept
PITCH, WIDTH, LEFT = 420, 220, 120

# Layouts: table -> (column, y).
MAIN = {
    'suppliers': (0, 200), 'operating_expenses': (2, 140), 'locations': (3, 140), 'users': (4, 140),
    'customers': (5, 140), 'vehicles': (6, 140),
    'supplier_bills': (0, 640), 'purchase_orders': (1, 640), 'stock_balances': (2, 640), 'stock_movements': (3, 640),
    'transfers': (4, 640), 'invoices': (5, 640), 'payments': (6, 640),
    'supplier_payments': (0, 1240), 'receipts': (1, 1240), 'purchase_order_lines': (2, 1240), 'products': (3, 1240),
    'transfer_lines': (4, 1240), 'invoice_items': (5, 1240), 'warranties': (6, 1240),
}
PAGES = [  # page name, title, system (None = all), layout
    ('ERD', 'AutoBattery ERD', None, MAIN),
    ('HQ', 'HQ', 'hq', {'locations': (0, 140), 'users': (1, 140)}),
    ('Procurement', 'Procurement', 'procurement', {
        'suppliers': (0, 140), 'purchase_orders': (1, 140), 'purchase_order_lines': (2, 140), 'products': (3, 140),
        'locations': (0, 560), 'receipts': (2, 500)}),
    ('Inventory', 'Inventory', 'inventory', {
        'stock_balances': (0, 140), 'locations': (1, 140), 'transfers': (2, 140),
        'products': (0, 700), 'stock_movements': (1, 700), 'transfer_lines': (2, 760)}),
    ('Sales', 'Sales', 'sales', {
        'customers': (0, 140), 'vehicles': (0, 500), 'invoices': (1, 140), 'locations': (2, 140), 'payments': (2, 460),
        'invoice_items': (1, 820), 'products': (0, 880), 'warranties': (2, 880)}),
    ('Accounting', 'Accounting', 'accounting', {
        'suppliers': (0, 140), 'receipts': (0, 500), 'supplier_bills': (1, 140), 'supplier_payments': (2, 140),
        'locations': (1, 600), 'operating_expenses': (2, 500)}),
]


def overlaps(a, b, pad=0):
    return (a[0] - pad < b[0] + b[2] and b[0] < a[0] + a[2] + pad
            and a[1] - pad < b[1] + b[3] and b[1] < a[1] + a[3] + pad)


def cells_of(box):
    """Grid cells a line may not enter: the box and its margin."""
    x, y, w, h = box
    for gx in range((x - MARGIN) // G, (x + w + MARGIN) // G + 1):
        for gy in range(-(-(y - MARGIN - OFF) // G), (y + h + MARGIN - OFF) // G + 1):
            yield gx, gy


def port(box, side, along):
    """(point on the table's edge, first free grid cell, direction out of the table)"""
    x, y, w, h = box
    p = {'L': (x, along), 'R': (x + w, along), 'U': (along, y), 'D': (along, y + h)}[side]
    dx, dy = DIRS[side]
    qx, qy = p[0] + dx * STUB, p[1] + dy * STUB
    if side in 'UD':              # reach the next grid row
        qy = (qy - OFF + (G - 1 if dy > 0 else 0)) // G * G + OFF
    return p, (qx // G, (qy - OFF) // G), side


class Lines:
    """Routes lines one by one; a cell used by one line can only be crossed at a right angle."""

    def __init__(self, width, height, blocked):
        self.w, self.h, self.blocked = width // G, height // G, blocked
        self.axis = {}            # grid cell -> 'h', 'v' or 'x' (a bend or crossing: nothing else may enter)
        self.taken = set()        # ports in use
        self.crossings = 0

    def route(self, starts, ends):
        """Cheapest path from any start port to any end port: (cost, cells, start, end), or None."""
        goal = {(e[1], BACK[e[2]]): e for e in ends}
        heap, best, came, n = [], {}, {}, 0
        for s in starts:
            if s[1] in self.blocked or s[1] in self.axis:
                continue
            key = (s[1], s[2])
            best[key], came[key] = 0, (None, s)
            heapq.heappush(heap, (0, n, key))
            n += 1
        while heap:
            cost, _, key = heapq.heappop(heap)
            if cost > best[key]:
                continue
            (x, y), d = key
            used = self.axis.get((x, y))
            if key in goal and not used:
                path, k, s = [], key, None
                while k:
                    path.append(k[0])
                    k, s = came[k]
                return cost, path[::-1], s, goal[key]
            for nd, (dx, dy) in DIRS.items():
                if nd == BACK[d] or (used and nd != d):
                    continue
                cell = (x + dx, y + dy)
                if not (1 <= cell[0] < self.w and 1 <= cell[1] < self.h) or cell in self.blocked:
                    continue
                mine = 'h' if dx else 'v'
                there = self.axis.get(cell)
                if there in ('x', mine):
                    continue
                c = cost + 1 + (BEND if nd != d else 0) + (CROSS if there else 0)
                for k in (-5, -4, -3, -2, -1, 1, 2, 3, 4, 5):       # keep parallel lines apart
                    beside = (cell[0], cell[1] + k) if dx else (cell[0] + k, cell[1])
                    if self.axis.get(beside) in (mine, 'x'):
                        c += {1: NEAR * 2, 2: NEAR}.get(abs(k), 1)
                nk = (cell, nd)
                if c < best.get(nk, float('inf')):
                    best[nk], came[nk] = c, (key, None)
                    heapq.heappush(heap, (c, n, nk))
                    n += 1
        return None

    def commit(self, path, s, e):
        """Marks the path as used and returns its corner points, ports included."""
        steps = [next(k for k, v in DIRS.items() if v == (b[0] - a[0], b[1] - a[1])) for a, b in zip(path, path[1:])]
        dirs = [s[2]] + steps + [BACK[e[2]]]
        for cell, a, b in zip(path, dirs, dirs[1:]):
            if cell in self.axis:
                self.crossings += 1
                self.axis[cell] = 'x'
            else:
                self.axis[cell] = 'x' if a != b else ('h' if a in 'LR' else 'v')
        self.taken.update((s[0], e[0]))
        pts = [s[0]] + [(gx * G, gy * G + OFF) for gx, gy in path] + [e[0]]
        out = [pts[0]]
        for q, r in zip(pts[1:], pts[2:]):
            o = out[-1]
            if not (o[0] == q[0] == r[0] or o[1] == q[1] == r[1]):
                out.append(q)
        return out + [pts[-1]]


def route_all(name, rels, boxes, row_y, size, blocked):
    def attempt(order):
        net, done, total = Lines(*size, blocked), {}, 0
        for r in order:
            rid, parent, _, child, col, *_ = r
            x, y, w, h = boxes[parent]
            # Rows holding a foreign key are kept for the lines arriving at them.
            fk_rows = {row_y[(q[3], q[4])] for q in rels if q[3] == parent}
            starts = [port(boxes[parent], s, v) for s in 'LR' for v in range(y + 15, y + h, erd.ROW) if v not in fk_rows]
            starts += [port(boxes[parent], s, v) for s in 'UD' for v in range(x + 30, x + w - 20, 40)]
            starts = [s for s in starts if s[0] not in net.taken]
            found = net.route(starts, [port(boxes[child], s, row_y[(child, col)]) for s in 'LR'])
            if not found:
                return None
            cost, path, s, e = found
            total += cost
            done[rid] = (net.commit(path, s, e), s, e)
        return total, net.crossings, done

    def length(r):
        a, b = boxes[r[1]], boxes[r[3]]
        return abs(a[0] - b[0]) + abs(a[1] - b[1])

    rng, best = random.Random(7), None
    for i in range(ATTEMPTS):
        got = attempt(sorted(rels, key=lambda r: length(r) + (rng.uniform(0, 900) if i else 0)))
        if got and (best is None or got[:2] < best[:2]):
            best = got
    if not best:
        raise SystemExit(f'{name}: no clear way for every line')
    return best


def segments(pts):
    return list(zip(pts, pts[1:]))


def place_label(text, pts, lines, walls):
    """A spot on the line touching no table, other label or other line: (position -1..1, box), box None if there is none."""
    lw, lh = len(text) * 6.2 + 8, 16
    others = walls + [(min(a[0], b[0]), min(a[1], b[1]), abs(a[0] - b[0]), abs(a[1] - b[1]))
                      for p in lines if p is not pts for a, b in segments(p)]
    total = sum(abs(a[0] - b[0]) + abs(a[1] - b[1]) for a, b in segments(pts))
    run, spots = 0, []
    for a, b in segments(pts):
        n = abs(a[0] - b[0]) + abs(a[1] - b[1])
        for t in range(0, n + 1, 5):
            cx, cy = a[0] + (b[0] - a[0]) * t / n, a[1] + (b[1] - a[1]) * t / n
            box = (cx - lw / 2, cy - lh / 2, lw, lh)
            at = run + t
            if min(at, total - at) > 22 and not any(overlaps(box, o, 4) for o in others):
                lies_along = a[1] == b[1] and min(t, n - t) >= lw / 2
                spots.append((0 if lies_along else 1, abs(at - total / 2), at, box))
        run += n
    if not spots:
        return 0, None
    _, _, at, box = min(spots)
    return at / total * 2 - 1, box


def build(name, title, system, layout, schema):
    page, table_id = erd.Page(name), {}
    for t, (c, y) in layout.items():
        table_id[t] = f'{name}-{page.n + 1}'
        page.table(schema, t, LEFT + c * PITCH, y)
    boxes = dict(page.boxes)
    row_y = {key: y for key, (_, y) in page.rows.items()}
    for t, a in boxes.items():
        for u, b in boxes.items():
            if t < u and overlaps(a, b, MARGIN):
                raise SystemExit(f'{name}: {t} and {u} overlap')
    right, bottom = page.extent()
    size = (right + 140, bottom + 80)
    rels = [r for r in erd.RELATIONSHIPS if r[1] in layout and r[3] in layout
            and (system is None or system in (erd.system_of(r[1]), erd.system_of(r[3])))]

    page.text(title, LEFT, 20, 420, 50, size=28)
    x = LEFT
    for _key, label, _db, colour, _light, tables in erd.SYSTEMS:
        if any(t in layout for t in tables):
            page.cells.append(f'<mxCell id="{page.nid()}" value="" style="rounded=0;html=1;fillColor={colour};strokeColor=none;" vertex="1" parent="1">'
                              f'<mxGeometry x="{x}" y="82" width="16" height="16" as="geometry"/></mxCell>')
            page.text(label, x + 22, 78, 90, 24, size=12, bold=0)
            x += 112

    blocked = {c for b in [*boxes.values(), (LEFT, 20, max(420, x - LEFT), 82)] for c in cells_of(b)}
    _, crossings, done = route_all(name, rels, boxes, row_y, size, blocked)

    walls, lines, unlabelled = list(page.walls), [d[0] for d in done.values()], []
    for rid, parent, pcard, child, col, ccard, verb, _rule in rels:
        pts, s, e = done[rid]
        bx, by, bw, bh = boxes[parent]
        at, box = place_label(verb, pts, lines, walls)
        if box:
            walls.append(box)
        else:
            unlabelled.append(verb)
        style = erd.EDGE_STYLE.format(
            start=erd.START[pcard], end=erd.END[ccard], fill=0,
            dashed='dashed=1;' if erd.system_of(parent) != erd.system_of(child) else '',
            ex=round((s[0][0] - bx) / bw, 5), ey=round((s[0][1] - by) / bh, 5), nx=0 if e[2] == 'L' else 1, ny=0.5)
        points = ''.join(f'<mxPoint x="{a}" y="{b}"/>' for a, b in pts[1:-1])
        page.cells.append(f'<mxCell id="{page.nid()}" value="{erd.esc(verb) if box else ""}" style="{style}" edge="1" parent="1" '
                          f'source="{table_id[parent]}" target="{page.rows[(child, col)][0]}"><mxGeometry x="{at:.4f}" relative="1" as="geometry">'
                          f'<mxPoint as="offset"/><Array as="points">{points}</Array></mxGeometry></mxCell>')
    print(f'{name}: {len(layout)} tables, {len(rels)} lines, {crossings} crossings, no room for label: {unlabelled or "none"}, page {size[0]}x{size[1]}')
    return page.xml(*size)


def main():
    schema = erd.parse_mysql()
    assert set(MAIN) == {t for *_, tables in erd.SYSTEMS for t in tables}, 'every business table needs a place'
    erd.width_of = lambda cols: WIDTH
    erd.HIDDEN.discard('password')      # users log in with it, so the ERD shows it
    pages = [build(*p, schema) for p in PAGES]
    with open(OUT, 'w') as f:
        f.write(f'<mxfile host="app.diagrams.net" compressed="false" pages="{len(pages)}">\n' + '\n'.join(pages) + '\n</mxfile>\n')
    print(OUT)


if __name__ == '__main__':
    main()
