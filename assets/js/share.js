/* Synapse AI — share page: renders replies as markdown, copies code, prints. */
(() => {
  'use strict';

  const data = document.getElementById('shareData');
  const articles = document.querySelectorAll('#shareMessages .message');

  if (data && window.SynapseMarkdown) {
    const messages = JSON.parse(data.textContent || '[]');

    // The server already printed every message as plain text; replies are re-rendered as markdown.
    messages.forEach((message, index) => {
      const article = articles[index];
      if (article && message.role === 'assistant') {
        article.querySelector('.message-content').innerHTML = window.SynapseMarkdown.render(message.content);
      }
    });
  }

  document.addEventListener('click', async event => {
    const button = event.target.closest('[data-copy-code]');
    if (!button) return;

    const code = button.closest('.code-block')?.querySelector('code');
    try {
      await navigator.clipboard.writeText(code ? code.textContent : '');
      button.textContent = 'Copied';
    } catch {
      button.textContent = 'Copy failed';
    }
    setTimeout(() => { button.textContent = 'Copy'; }, 1500);
  });

  if (document.body.dataset.print === '1') {
    window.addEventListener('load', () => setTimeout(() => window.print(), 300));
  }
})();
