/**
 * @file
 * Preserves new-tab navigation for HTMX data-access redirects.
 */

(function (Drupal, once) {
  "use strict";

  Drupal.behaviors.metsisDataAccess = {
    attach(context) {
      once("metsis-data-access", ".metsis-data-access-option", context).forEach(
        (button) => {
          let tab = null;
          let pending = false;
          let originalLabel = "";

          button.addEventListener(
            "click",
            (event) => {
              if (!button.hasAttribute("data-metsis-new-tab")) {
                return;
              }
              if (pending) {
                event.preventDefault();
                event.stopImmediatePropagation();
                return;
              }
              tab = window.open("", "_blank");
              if (!tab) {
                event.preventDefault();
                event.stopImmediatePropagation();
                window.alert(
                  Drupal.t("Allow pop-ups to open this data resource."),
                );
                return;
              }
              tab.opener = null;
              const referrer = tab.document.createElement("meta");
              referrer.name = "referrer";
              referrer.content = "no-referrer";
              tab.document.head.appendChild(referrer);
              tab.document.body.textContent = Drupal.t(
                "Opening data resource...",
              );
              pending = true;
            },
            true,
          );

          button.addEventListener("htmx:beforeRequest", () => {
            originalLabel = button.value;
            button.value = Drupal.t("Opening...");
            button.disabled = true;
            button.setAttribute("aria-busy", "true");
          });

          button.addEventListener("htmx:beforeOnLoad", (event) => {
            const xhr = event.detail.xhr;
            const destination = xhr.getResponseHeader("HX-Redirect");
            if (!destination && xhr.status >= 200 && xhr.status < 300) {
              event.preventDefault();
              window.alert(
                Drupal.t("Unable to open the data resource. Please try again."),
              );
              return;
            }
            if (pending && destination) {
              event.preventDefault();
              if (!tab.closed) {
                tab.location.replace(destination);
              }
              tab = null;
            } else if (destination) {
              event.preventDefault();
              const link = document.createElement("a");
              link.href = destination;
              link.download = "";
              link.rel = "noopener noreferrer";
              link.referrerPolicy = "no-referrer";
              link.hidden = true;
              document.body.appendChild(link);
              link.click();
              link.remove();
            }
          });

          button.addEventListener("htmx:afterRequest", () => {
            if (tab && !tab.closed) {
              tab.close();
            }
            tab = null;
            pending = false;
            button.value = originalLabel;
            button.disabled = false;
            button.removeAttribute("aria-busy");
          });

          ["htmx:responseError", "htmx:sendError", "htmx:timeout"].forEach(
            (name) => {
              button.addEventListener(name, () => {
                window.alert(
                  Drupal.t(
                    "Unable to open the data resource. Please try again.",
                  ),
                );
              });
            },
          );
        },
      );
    },
  };
})(Drupal, once);
