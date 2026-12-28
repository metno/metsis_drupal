import { render } from "preact";
import WMSLayerManager from "../src/components/WMSLayerManager.jsx";
import WMSResourcesOverlayControl from "../src/components/WMSResourcesOverlayControl.jsx";

const capabilities = `<?xml version="1.0"?>
<WMS_Capabilities version="1.3.0" xmlns="http://www.opengis.net/wms">
  <Service><Name>WMS</Name><Title>Test</Title></Service>
  <Capability><Layer><Title>Root</Title>
    <Layer><Name>first</Name><Title>First</Title></Layer>
    <Layer><Name>second</Name><Title>Second</Title></Layer>
  </Layer></Capability>
</WMS_Capabilities>`;

function assert(condition, message) {
  if (!condition) throw new Error(message);
}

async function waitFor(predicate, message) {
  const deadline = performance.now() + 5000;
  while (performance.now() < deadline) {
    if (predicate()) return;
    await new Promise((resolve) => setTimeout(resolve, 20));
  }
  throw new Error(message);
}

function changeSlider(container, value) {
  const input = container.querySelector('input[type="range"]');
  assert(input && input.min === "0" && input.max === "1", "Slider range");
  input.value = String(value);
  input.dispatchEvent(new Event("input", { bubbles: true }));
}

function createMap() {
  const base = { getOpacity: () => 1 };
  const layers = [base];
  return {
    base,
    layers,
    addLayer: (layer) => layers.push(layer),
    removeLayer: (layer) => layers.splice(layers.indexOf(layer), 1),
  };
}

export async function testWmsOpacity() {
  const originalFetch = window.fetch;
  const root = document.createElement("div");
  document.body.append(root);
  window.fetch = async () => new Response(capabilities);
  try {
    const map = createMap();
    render(
      <WMSLayerManager
        mapInstance={map}
        wmsConfig={{ wmsUrls: ["https://example.test/wms"] }}
      />,
      root,
    );
    await waitFor(() => map.layers.length === 2, "Standalone layer not ready");
    assert(map.layers[1].getOpacity() === 0.7, "Standalone default opacity");
    for (const value of [0, 1, 0.37]) {
      changeSlider(root, value);
      await waitFor(
        () => map.layers[1].getOpacity() === value,
        "Standalone opacity did not update",
      );
    }
    const firstLayer = map.layers[1];
    const select = root.querySelector("select");
    select.value = "second";
    select.dispatchEvent(new Event("change", { bubbles: true }));
    await waitFor(
      () => map.layers.length === 2 && map.layers[1] !== firstLayer,
      "Standalone layer was not replaced",
    );
    assert(map.layers[1].getOpacity() === 0.37, "Replacement opacity");
    assert(map.base.getOpacity() === 1, "Standalone base opacity changed");
    render(null, root);

    const overlayMap = createMap();
    const features = {
      features: [
        {
          properties: {
            wms_resources: [
              { url: "https://example.test/one" },
              { url: "https://example.test/two" },
            ],
          },
        },
      ],
    };
    let release;
    window.fetch = () =>
      new Promise((resolve) => {
        release ??= [];
        release.push(() => resolve(new Response(capabilities)));
      });
    render(
      <WMSResourcesOverlayControl
        mapInstance={overlayMap}
        geojsonFeatures={features}
        wmsConfig={{}}
      />,
      root,
    );
    await waitFor(
      () => root.querySelector("button"),
      "Overlay control missing",
    );
    root.querySelector("button").click();
    await waitFor(() => release?.length === 2, "Capabilities not requested");
    assert(
      root.querySelector('input[type="range"]').value === "0.7",
      "Overlay default opacity",
    );
    changeSlider(root, 0.23);
    await waitFor(
      () => root.textContent.includes("23%"),
      "Loading opacity not updated",
    );
    release.forEach((resolve) => resolve());
    await waitFor(() => overlayMap.layers.length === 3, "Overlays not ready");
    assert(
      overlayMap.layers.slice(1).every((layer) => layer.getOpacity() === 0.23),
      "Overlays ignored opacity selected during loading",
    );
    for (const value of [0, 1, 0.42]) {
      changeSlider(root, value);
      await waitFor(
        () =>
          overlayMap.layers
            .slice(1)
            .every((layer) => layer.getOpacity() === value),
        "Overlay opacity did not update",
      );
    }
    const sharedLayerSelect = root.querySelector("select");
    sharedLayerSelect.value = "second";
    sharedLayerSelect.dispatchEvent(new Event("change", { bubbles: true }));
    await waitFor(
      () =>
        overlayMap.layers
          .slice(1)
          .every((layer) => layer.getSource().getParams().LAYERS === "second"),
      "Shared layer selection did not update",
    );
    assert(
      overlayMap.layers.slice(1).every((layer) => layer.getOpacity() === 0.42),
      "Layer selection changed overlay opacity",
    );
    assert(overlayMap.base.getOpacity() === 1, "Overlay base opacity changed");
    root.querySelector("button").click();
    await waitFor(() => overlayMap.layers.length === 1, "Overlays not removed");
    root.querySelector("button").click();
    await waitFor(() => release.length === 4, "Capabilities not re-requested");
    release.slice(2).forEach((resolve) => resolve());
    await waitFor(
      () => overlayMap.layers.length === 3,
      "Overlays not restored",
    );
    assert(
      overlayMap.layers.slice(1).every((layer) => layer.getOpacity() === 0.42),
      "Restored overlays lost opacity",
    );
    return "Standalone and overlay opacity checks passed";
  } finally {
    render(null, root);
    root.remove();
    window.fetch = originalFetch;
  }
}
