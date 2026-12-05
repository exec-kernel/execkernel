// Pass a terminal payload and an empty element owned by your result view.
// The application supplies this renderer; ExecKernel does not create it.
export function renderCopyCodes(payload, target, clipboard = globalThis.navigator?.clipboard) {
  target.replaceChildren();
  if (payload.type !== "terminal") return;

  for (const output of payload.outputs) {
    if (output.type !== "copy-code") continue;

    const section = document.createElement("section");
    const code = document.createElement("code");
    code.textContent = output.content;
    const button = document.createElement("button");
    button.type = "button";
    button.textContent = output.label;
    const status = document.createElement("p");
    status.setAttribute("role", "status");

    button.addEventListener("click", async () => {
      try {
        if (!clipboard?.writeText) throw new Error("Clipboard unavailable");
        await clipboard.writeText(output.content);
        status.textContent = output.lang === "es" ? "Código copiado." : "Code copied.";
      } catch {
        status.textContent = output.lang === "es"
          ? "No se pudo copiar. Selecciona y copia el código manualmente."
          : "Copying failed. Select and copy the code manually.";
      }
    });

    section.append(code, button, status);
    target.append(section);
  }
}
