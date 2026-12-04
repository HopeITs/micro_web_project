// Minimal in-memory IndexedDB fake: only what resources/js/offline/db.js uses.
// Keys are compared by JSON encoding (strings, numbers, arrays of them); no ordering or ranges.

const enc = (k) => JSON.stringify(k);
const clone = (v) => structuredClone(v);

function pick(row, path) {
    if (Array.isArray(path)) {
        const out = path.map((p) => row[p]);
        return out.some((v) => v === undefined) ? undefined : out;
    }
    return row[path];
}

class FakeRequest {
    constructor() {
        this.result = undefined;
        this.error = null;
        this.onsuccess = null;
        this.onerror = null;
    }
}

class FakeStore {
    constructor(name, keyPath, tx) {
        this.name = name;
        this.keyPath = keyPath;
        this.indexes = new Map(); // name -> keyPath
        this.rows = new Map(); // enc(primary) -> row
        this.tx = tx;
    }

    createIndex(name, keyPath) {
        this.indexes.set(name, keyPath);
        return {};
    }

    _run(fn) {
        const r = new FakeRequest();
        this.tx._pending++;
        let value;
        let err = null;
        try {
            value = fn();
        } catch (e) {
            err = e;
        }
        Promise.resolve().then(() => {
            if (err) {
                r.error = err;
                r.onerror?.({ target: r });
            } else {
                r.result = value;
                r.onsuccess?.({ target: r });
            }
            this.tx._pending--;
            this.tx._scheduleCheck();
        });
        return r;
    }

    put(value) {
        return this._run(() => {
            this.tx._assertWritable();
            const key = pick(value, this.keyPath);
            if (key === undefined) throw new Error('DataError: no key');
            this.rows.set(enc(key), clone(value));
            return key;
        });
    }

    get(key) {
        return this._run(() => {
            const row = this.rows.get(enc(key));
            return row === undefined ? undefined : clone(row);
        });
    }

    delete(key) {
        return this._run(() => {
            this.tx._assertWritable();
            this.rows.delete(enc(key));
        });
    }

    getAll(key) {
        return this._run(() => [...this.rows.values()].map(clone));
    }

    getAllKeys() {
        return this._run(() => [...this.rows.values()].map((r) => pick(r, this.keyPath)));
    }

    index(name) {
        const kp = this.indexes.get(name);
        if (kp === undefined) throw new Error(`NotFoundError: index ${name}`);
        const matching = (key) => [...this.rows.values()].filter((r) => {
            const v = pick(r, kp);
            return v !== undefined && enc(v) === enc(key);
        });
        return {
            getAll: (key) => this._run(() => matching(key).map(clone)),
            getAllKeys: (key) => this._run(() => matching(key).map((r) => pick(r, this.keyPath))),
        };
    }
}

class FakeTx {
    constructor(db, names, mode) {
        this.db = db;
        this.mode = mode;
        this._names = names;
        this._pending = 0;
        this._done = false;
        this.oncomplete = null;
        this.onerror = null;
        this.onabort = null;
        this.error = null;
        this._snapshot = mode === 'readwrite' ? db._snapshot() : null;
        // bind stores to this transaction
        this._stores = {};
        names.forEach((n) => {
            const src = db._stores.get(n);
            if (!src) throw new Error(`NotFoundError: store ${n}`);
            const s = Object.create(src);
            s.tx = this;
            this._stores[n] = s;
        });
        this._scheduleCheck();
    }

    _assertWritable() {
        if (this.mode !== 'readwrite') throw new Error('ReadOnlyError');
    }

    objectStore(n) {
        return this._stores[n];
    }

    _scheduleCheck() {
        setTimeout(() => {
            if (!this._done && this._pending === 0) {
                this._done = true;
                this.oncomplete?.({});
            }
        }, 0);
    }

    abort() {
        if (this._done) throw new Error('InvalidStateError');
        this._done = true;
        if (this._snapshot) this.db._restore(this._snapshot);
        this.error = new Error('AbortError');
        setTimeout(() => this.onabort?.({}), 0);
    }
}

class FakeDb {
    constructor() {
        this._stores = new Map();
        this.objectStoreNames = { contains: (n) => this._stores.has(n) };
    }

    createObjectStore(name, { keyPath }) {
        const s = new FakeStore(name, keyPath, null);
        this._stores.set(name, s);
        return s;
    }

    transaction(names, mode = 'readonly') {
        return new FakeTx(this, Array.isArray(names) ? names : [names], mode);
    }

    close() {}

    _snapshot() {
        return [...this._stores.values()].map((s) => [s, new Map(s.rows)]);
    }

    _restore(snap) {
        snap.forEach(([s, rows]) => {
            s.rows = rows;
        });
    }
}

export class FakeIDBFactory {
    constructor() {
        this._dbs = new Map(); // name -> {version, db}
    }

    open(name, version) {
        const r = new FakeRequest();
        r.onupgradeneeded = null;
        setTimeout(() => {
            let entry = this._dbs.get(name);
            if (!entry) {
                entry = { version: 0, db: new FakeDb() };
                this._dbs.set(name, entry);
            }
            r.result = entry.db;
            if (entry.version < version) {
                r.onupgradeneeded?.({ oldVersion: entry.version, target: r });
                entry.version = version;
            }
            r.onsuccess?.({ target: r });
        }, 0);
        return r;
    }
}
