/* Startup and decoder smoke with mocked browser globals. Does not run the VM. */
const assert = require("node:assert/strict");
const fs = require("node:fs");
const path = require("node:path");
const vm = require("node:vm");

const html = fs.readFileSync(path.join(__dirname, "index.php"), "utf8");
const sources = [...html.matchAll(/<script src="([^"]+)"><\/script>/g)].map(m => m[1]);
assert.deepEqual(sources, ["js/apiargs.js", "js/apinargs.js", "js/exec.js", "js/main.js"]);
const inline = html.match(/<script type="HEXScript">([^<]+)<\/script>/)[1];
assert.equal(inline, "FFF");

function test(input, expected) {
    const alerts = [];
    const listeners = new Map();
    const script = {
        innerHTML: input,
        getAttribute: name => name === "type" ? "HEXScript" : null,
        hasAttribute: () => false
    };
    const scope = {
        alert: value => alerts.push(String(value)),
        XMLHttpRequest: class {
            open() { throw new Error("Network requests are not allowed in this smoke test"); }
        },
        document: { getElementsByTagName: name => name === "SCRIPT" ? [script] : [] },
        addEventListener: (name, fn) => {
            assert(!listeners.has(name));
            listeners.set(name, fn);
        }
    };
    scope.window = scope;
    const context = vm.createContext(scope);
    for (const source of sources) {
        vm.runInContext(fs.readFileSync(path.join(__dirname, source), "utf8"), context, {filename: source});
    }
    assert.deepEqual([...listeners.keys()], ["DOMContentLoaded", "load"]);
    for (const event of ["DOMContentLoaded", "load", "DOMContentLoaded", "load"]) {
        listeners.get(event)();
    }
    assert.deepEqual(alerts, [expected]);
}

test(inline, "255,15");
test("500354C27D", "80,3,84,194,125");
console.log("BinaryScript startup/decoder: 2 checks passed (mocked browser, VM disabled).");
