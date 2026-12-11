"""Orthogonal line routing that keeps lines off boxes (tables, processes, stores).

A* search on a 10 px grid: boxes (with a margin) are walls, bends cost extra, and cells already used by other lines cost
a little more, so lines spread out instead of piling up. Used by build-erd.py for every relationship and data flow.
"""
import heapq

STEP = 10
MARGIN = 20          # free space kept around every box
OUT = 30             # every line leaves and enters a box straight for this long
BEND = 12            # cost of a bend, in grid steps
SHARED = 4           # cost of running along another line
OY = 5               # grid rows sit at 5, 15, 25 ... so they meet table rows (30 px tall) in the middle

DIRS = {'left': (-1, 0), 'right': (1, 0), 'up': (0, -1), 'down': (0, 1)}


class Router:
    def __init__(self, boxes, width, height):
        self.w, self.h = width // STEP + 1, height // STEP + 1
        self.blocked = set()
        for x, y, w, h in boxes:
            for gx in range(int((x - MARGIN) // STEP), int((x + w + MARGIN) // STEP) + 1):
                for gy in range(int((y - MARGIN - OY) // STEP), int((y + h + MARGIN - OY) // STEP) + 1):
                    self.blocked.add((gx, gy))
        self.used = {}

    def route(self, start, start_dir, end, end_dir):
        """start/end: port points on a box edge; *_dir: the direction the line leaves start / arrives at end.
        Returns (cost, corner points between the two ports), or (inf, None) when there is no way through."""
        sx, sy = start
        ex, ey = end
        dx, dy = DIRS[start_dir]
        a = (round((sx + dx * OUT) / STEP), round((sy + dy * OUT - OY) / STEP))
        edx, edy = DIRS[end_dir]
        b = (round((ex - edx * OUT) / STEP), round((ey - edy * OUT - OY) / STEP))
        if a in self.blocked or b in self.blocked:
            return float('inf'), None
        goal_dir = end_dir
        open_ = [(0, 0, a, start_dir)]
        best = {(a, start_dir): 0}
        came = {}
        while open_:
            _, cost, cell, d = heapq.heappop(open_)
            if cell == b and d == goal_dir:
                break
            if best.get((cell, d), float('inf')) < cost:
                continue
            for nd, (mx, my) in DIRS.items():
                if (DIRS[nd][0] == -DIRS[d][0] and DIRS[nd][1] == -DIRS[d][1]):
                    continue
                nxt = (cell[0] + mx, cell[1] + my)
                if not (0 <= nxt[0] < self.w and 0 <= nxt[1] < self.h) or nxt in self.blocked:
                    continue
                c = cost + 1 + (BEND if nd != d else 0) + SHARED * self.used.get(nxt, 0)
                if c < best.get((nxt, nd), float('inf')):
                    best[(nxt, nd)] = c
                    came[(nxt, nd)] = (cell, d)
                    h = abs(nxt[0] - b[0]) + abs(nxt[1] - b[1])
                    heapq.heappush(open_, (c + h, c, nxt, nd))
        else:
            return float('inf'), None
        # Walk back.
        path, key = [], (b, goal_dir)
        while key in came:
            path.append(key[0])
            key = came[key]
        path.append(a)
        path.reverse()
        return best[(b, goal_dir)], path

    def commit(self, path):
        for cell in path:
            self.used[cell] = self.used.get(cell, 0) + 1

    @staticmethod
    def corners(start, path, end):
        """Grid path -> the points where the line turns (what draw.io needs), from port to port."""
        pts = [start] + [(gx * STEP, gy * STEP + OY) for gx, gy in path] + [end]
        # Straighten the first and last legs onto the port's row / column.
        out = [pts[0]]
        for p in pts[1:]:
            out.append(p)
        simple = [out[0]]
        for i in range(1, len(out) - 1):
            p0, p1, p2 = simple[-1], out[i], out[i + 1]
            if (p0[0] == p1[0] == p2[0]) or (p0[1] == p1[1] == p2[1]):
                continue
            simple.append(p1)
        simple.append(out[-1])
        return simple[1:-1]
