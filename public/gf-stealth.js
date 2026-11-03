(function () {
  function revealWidget(wrapper) {
    if (!wrapper) {
      return;
    }

    wrapper.classList.add("cb-openporte-companion-gf-widget--visible");
    wrapper.setAttribute("aria-hidden", "false");
    wrapper.scrollIntoView({ behavior: "smooth", block: "nearest" });
  }

  function bindWidget(wrapper) {
    if (wrapper.dataset.cbOpenporteBound === "1") {
      return;
    }

    wrapper.dataset.cbOpenporteBound = "1";

    if (wrapper.classList.contains("cb-openporte-companion-gf-widget--visible")) {
      return;
    }

    var widget = wrapper.querySelector("altcha-widget");

    if (!widget) {
      return;
    }

    ["error", "expired", "verifyerror", "statechange"].forEach(function (eventName) {
      widget.addEventListener(eventName, function (event) {
        var state =
          event && event.detail && event.detail.state ? String(event.detail.state) : "";

        if (
          eventName === "error" ||
          eventName === "expired" ||
          eventName === "verifyerror" ||
          state === "error" ||
          state === "expired"
        ) {
          revealWidget(wrapper);
        }
      });
    });
  }

  function initStealthWidgets(root) {
    var scope = root && root.querySelectorAll ? root : document;

    scope.querySelectorAll(".cb-openporte-companion-gf-widget").forEach(bindWidget);
  }

  document.addEventListener("DOMContentLoaded", function () {
    initStealthWidgets(document);
  });

  document.addEventListener("gform/post_render", function (event) {
    var formId = event.detail && event.detail.formId;

    if (!formId) {
      initStealthWidgets(document);
      return;
    }

    var form = document.getElementById("gform_" + formId);

    if (form) {
      initStealthWidgets(form);
    }
  });
})();
