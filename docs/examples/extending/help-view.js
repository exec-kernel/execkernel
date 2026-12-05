// The rest of your application renders the title and choices.
// Call this whenever you render a fresh payload.
export function renderLearningHelp(payload, element) {
  const help = payload.extras?.learningHelp;
  const text = typeof help?.text === "string" ? help.text : "";
  element.textContent = text;
  element.hidden = text === "";
}
