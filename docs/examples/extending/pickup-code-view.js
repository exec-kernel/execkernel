for (const output of payload.outputs ?? []) {
  if (output.type !== 'pickup-code') continue;
  const button = document.createElement('button');
  button.textContent = `${output.label}: ${output.content}`;
  button.onclick = async () => {
    try {
      await navigator.clipboard.writeText(output.content);
    } catch {
      button.textContent = 'Copy manually: ' + output.content;
    }
  };
  document.getElementById('results').append(button);
}
