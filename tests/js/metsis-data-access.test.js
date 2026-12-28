import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import test from "node:test";
import vm from "node:vm";

const source = readFileSync(
  new URL("../../js/metsis-data-access.js", import.meta.url),
  "utf8",
);

function setup(newTab = true, allowPopup = true) {
  const listeners = new Map();
  const attributes = new Set(newTab ? ["data-metsis-new-tab"] : []);
  const button = {
    value: "Original label",
    disabled: false,
    addEventListener(name, callback) {
      listeners.set(name, callback);
    },
    hasAttribute(name) {
      return attributes.has(name);
    },
    setAttribute(name) {
      attributes.add(name);
    },
    removeAttribute(name) {
      attributes.delete(name);
    },
  };
  const tab = {
    opener: {},
    closed: false,
    document: {
      createElement: () => ({}),
      head: {
        appendChild(element) {
          tab.referrer = element;
        },
      },
      body: {},
    },
    location: {
      replace(destination) {
        tab.destination = destination;
      },
    },
    close() {
      this.closed = true;
    },
  };
  const alerts = [];
  const link = {
    click() {
      this.clicked = true;
    },
    remove() {
      this.removed = true;
    },
  };
  const document = {
    createElement: () => link,
    body: { appendChild() {} },
  };
  const window = {
    open: () => (allowPopup ? tab : null),
    alert: (message) => alerts.push(message),
  };
  const Drupal = { behaviors: {}, t: (message) => message };
  vm.runInNewContext(source, {
    Drupal,
    once: () => [button],
    window,
    document,
  });
  Drupal.behaviors.metsisDataAccess.attach({});
  return {
    button,
    tab,
    link,
    alerts,
    dispatch(name, event = {}) {
      listeners.get(name)(event);
    },
  };
}

test("direct downloads show progress and retain download and referrer behavior", () => {
  const fixture = setup(false);
  fixture.dispatch("htmx:beforeRequest");
  assert.equal(fixture.button.disabled, true);
  assert.equal(fixture.button.value, "Opening...");
  let prevented = false;
  fixture.dispatch("htmx:beforeOnLoad", {
    detail: {
      xhr: {
        status: 200,
        getResponseHeader: () => "https://example.test/a.nc",
      },
    },
    preventDefault: () => {
      prevented = true;
    },
  });
  assert.equal(prevented, true);
  assert.equal(fixture.link.href, "https://example.test/a.nc");
  assert.equal(fixture.link.download, "");
  assert.equal(fixture.link.referrerPolicy, "no-referrer");
  assert.equal(fixture.link.clicked, true);
  assert.equal(fixture.link.removed, true);
  fixture.dispatch("htmx:afterRequest");
  assert.equal(fixture.button.disabled, false);
  assert.equal(fixture.button.value, "Original label");
});

test("service resources open the HTMX destination in a separate tab", () => {
  const fixture = setup();
  fixture.dispatch("click");
  assert.equal(fixture.tab.opener, null);
  assert.equal(fixture.tab.referrer.content, "no-referrer");
  assert.equal(
    fixture.tab.document.body.textContent,
    "Opening data resource...",
  );
  fixture.dispatch("htmx:beforeRequest");
  let duplicateStopped = false;
  fixture.dispatch("click", {
    preventDefault() {},
    stopImmediatePropagation() {
      duplicateStopped = true;
    },
  });
  assert.equal(duplicateStopped, true);
  let prevented = false;
  fixture.dispatch("htmx:beforeOnLoad", {
    detail: {
      xhr: {
        status: 200,
        getResponseHeader: () => "https://example.test/data.html",
      },
    },
    preventDefault: () => {
      prevented = true;
    },
  });
  fixture.dispatch("htmx:afterRequest");
  assert.equal(prevented, true);
  assert.equal(fixture.tab.destination, "https://example.test/data.html");
  assert.equal(fixture.tab.closed, false);
  assert.equal(fixture.button.disabled, false);
});

test("a successful response without a redirect reports an error", () => {
  const fixture = setup();
  fixture.dispatch("click");
  fixture.dispatch("htmx:beforeRequest");
  let prevented = false;
  fixture.dispatch("htmx:beforeOnLoad", {
    detail: { xhr: { status: 200, getResponseHeader: () => null } },
    preventDefault: () => {
      prevented = true;
    },
  });
  fixture.dispatch("htmx:afterRequest");
  assert.equal(prevented, true);
  assert.equal(fixture.tab.closed, true);
  assert.equal(fixture.alerts.length, 1);
});

test("failed requests close the pending tab and report the error", () => {
  const fixture = setup();
  fixture.dispatch("click");
  fixture.dispatch("htmx:beforeRequest");
  fixture.dispatch("htmx:responseError");
  fixture.dispatch("htmx:afterRequest");
  assert.equal(fixture.tab.closed, true);
  assert.equal(fixture.button.disabled, false);
  assert.deepEqual(fixture.alerts, [
    "Unable to open the data resource. Please try again.",
  ]);
});

test("blocked pop-ups prevent the request and report the problem", () => {
  const fixture = setup(true, false);
  let prevented = false;
  let stopped = false;
  fixture.dispatch("click", {
    preventDefault() {
      prevented = true;
    },
    stopImmediatePropagation() {
      stopped = true;
    },
  });
  assert.equal(prevented, true);
  assert.equal(stopped, true);
  assert.deepEqual(fixture.alerts, [
    "Allow pop-ups to open this data resource.",
  ]);
});
