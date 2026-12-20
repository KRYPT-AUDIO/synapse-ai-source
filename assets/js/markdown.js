/* Synapse AI — markdown renderer.
   Used by the chat (app.js) and the public share page (share.php).
   Exposes window.SynapseMarkdown.render(text) -> HTML string. */
(() => {
  'use strict';

  const esc = value => String(value).replace(/[&<>"']/g, character => ({
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
    '"': '&quot;',
    "'": '&#39;'
  })[character]);

  /* ---------- Markdown ----------
     A small renderer for the markdown chat models write. Every piece of text
     is escaped before any tag is added, so model output can never inject HTML.
     It copes with unfinished input (an open code fence mid-stream). */

  function renderInline(text) {
    const codeSpans = [];
    let output = text.replace(/`([^`\n]+)`/g, (_, code) => {
      codeSpans.push(`<code>${esc(code)}</code>`);
      return `\u0000${codeSpans.length - 1}\u0000`;
    });

    output = esc(output);
    output = output.replace(
      /\[([^\]\n]+)\]\((https?:\/\/[^\s)]+|mailto:[^\s)]+)\)/g,
      '<a href="$2" target="_blank" rel="noopener noreferrer">$1</a>'
    );
    output = output.replace(
      /(^|[\s(])(https?:\/\/[^\s<)]+[^\s<).,;:!?'"])/g,
      '$1<a href="$2" target="_blank" rel="noopener noreferrer">$2</a>'
    );
    output = output.replace(/\*\*(?=\S)([\s\S]*?\S)\*\*/g, '<strong>$1</strong>');
    output = output.replace(/__(?=\S)([\s\S]*?\S)__/g, '<strong>$1</strong>');
    output = output.replace(/(^|[^*\w])\*(?=\S)([^*\n]*?\S)\*(?!\*)/g, '$1<em>$2</em>');
    output = output.replace(/(^|[^_\w])_(?=\S)([^_\n]*?\S)_(?![_\w])/g, '$1<em>$2</em>');
    output = output.replace(/~~(?=\S)([\s\S]*?\S)~~/g, '<del>$1</del>');

    return output.replace(/\u0000(\d+)\u0000/g, (_, index) => codeSpans[Number(index)]);
  }

  const keywordPattern = new RegExp('^(?:' + [
    'abstract', 'and', 'as', 'async', 'await', 'break', 'case', 'catch', 'class', 'const',
    'continue', 'def', 'default', 'del', 'do', 'echo', 'elif', 'else', 'enum', 'except',
    'export', 'extends', 'false', 'False', 'final', 'finally', 'fn', 'for', 'foreach',
    'from', 'func', 'function', 'global', 'go', 'if', 'impl', 'implements', 'import', 'in',
    'interface', 'is', 'lambda', 'let', 'match', 'mut', 'new', 'nil', 'None', 'not', 'null',
    'or', 'package', 'pass', 'private', 'protected', 'pub', 'public', 'raise', 'readonly',
    'require', 'return', 'self', 'static', 'struct', 'super', 'switch', 'this', 'throw',
    'true', 'True', 'try', 'type', 'typeof', 'undefined', 'use', 'var', 'void', 'while',
    'with', 'yield', 'SELECT', 'FROM', 'WHERE', 'INSERT', 'INTO', 'VALUES', 'UPDATE', 'SET',
    'DELETE', 'CREATE', 'TABLE', 'JOIN', 'ON', 'ORDER', 'BY', 'GROUP', 'LIMIT', 'AND', 'OR', 'NOT'
  ].join('|') + ')$');

  // Comments, strings, numbers and words, in that order of priority.
  const tokenPattern = /(\/\*[\s\S]*?(?:\*\/|$)|\/\/[^\n]*|<!--[\s\S]*?(?:-->|$)|#[^\n]*|--[^\n]*)|("(?:\\.|[^"\\\n])*"?|'(?:\\.|[^'\\\n])*'?|`(?:\\.|[^`\\])*`?)|(\b\d+(?:\.\d+)?\b)|([A-Za-z_$][\w$]*)/g;
  const hashCommentLanguages = /^(py|python|sh|bash|shell|zsh|rb|ruby|r|yaml|yml|toml|ini|conf|perl|php|dockerfile|makefile)$/i;
  const dashCommentLanguages = /^(sql|lua|haskell|hs)$/i;

  function highlightCode(code, language) {
    const allowHash = hashCommentLanguages.test(language);
    const allowDash = dashCommentLanguages.test(language);
    let output = '';
    let last = 0;

    code.replace(tokenPattern, (match, comment, string, number, word, offset) => {
      let className = '';

      if (comment) {
        const isHash = match.startsWith('#');
        const isDash = match.startsWith('--');
        if ((isHash && !allowHash) || (isDash && !allowDash)) return match;
        className = 'tok-comment';
      } else if (string) {
        className = 'tok-string';
      } else if (number) {
        className = 'tok-number';
      } else if (word && keywordPattern.test(word)) {
        className = 'tok-keyword';
      } else {
        return match;
      }

      output += esc(code.slice(last, offset)) + `<span class="${className}">${esc(match)}</span>`;
      last = offset + match.length;
      return match;
    });

    return output + esc(code.slice(last));
  }

  function renderCodeBlock(code, language) {
    const label = language ? esc(language) : 'code';
    return `<div class="code-block">
      <div class="code-head">
        <span class="code-language">${label}</span>
        <button type="button" class="code-copy" data-copy-code>Copy</button>
      </div>
      <pre><code>${highlightCode(code, language)}</code></pre>
    </div>`;
  }

  function renderList(lines) {
    // Each line: { indent, ordered, text, start }. Nesting follows indentation.
    let html = '';
    const stack = [];

    lines.forEach(line => {
      while (stack.length && line.indent < stack[stack.length - 1].indent) {
        html += `</li></${stack.pop().tag}>`;
      }

      const top = stack[stack.length - 1];
      const tag = line.ordered ? 'ol' : 'ul';

      if (!top || line.indent > top.indent) {
        const start = line.ordered && line.start !== 1 ? ` start="${line.start}"` : '';
        html += `<${tag}${start}>`;
        stack.push({ indent: line.indent, tag });
      } else {
        html += '</li>';
      }

      html += `<li>${renderInline(line.text)}`;
    });

    while (stack.length) html += `</li></${stack.pop().tag}>`;
    return html;
  }

  function renderTable(rows) {
    const cells = row => row.trim().replace(/^\||\|$/g, '').split('|').map(cell => cell.trim());
    const header = cells(rows[0]);
    const body = rows.slice(2).map(cells);

    return `<div class="table-wrap"><table>
      <thead><tr>${header.map(cell => `<th>${renderInline(cell)}</th>`).join('')}</tr></thead>
      <tbody>${body.map(row => `<tr>${header.map((_, i) => `<td>${renderInline(row[i] || '')}</td>`).join('')}</tr>`).join('')}</tbody>
    </table></div>`;
  }

  function renderMarkdown(source) {
    const lines = String(source).replace(/\r\n?/g, '\n').split('\n');
    const listItem = /^(\s*)([-*+]|(\d+)[.)])\s+(.*)$/;
    const tableDivider = /^\s*\|?\s*:?-+:?\s*(\|\s*:?-+:?\s*)*\|?\s*$/;
    const tableStart = index => lines[index].includes('|') && index + 1 < lines.length && tableDivider.test(lines[index + 1]);
    let html = '';
    let i = 0;

    while (i < lines.length) {
      const line = lines[i];

      const fence = line.match(/^\s*(```|~~~)\s*([\w+#.-]*)/);
      if (fence) {
        const code = [];
        i++;
        while (i < lines.length && !lines[i].trim().startsWith(fence[1])) code.push(lines[i++]);
        i++;
        html += renderCodeBlock(code.join('\n'), fence[2]);
        continue;
      }

      if (!line.trim()) {
        i++;
        continue;
      }

      const heading = line.match(/^(#{1,6})\s+(.*?)\s*#*$/);
      if (heading) {
        const level = Math.min(heading[1].length + 2, 6);
        html += `<h${level}>${renderInline(heading[2])}</h${level}>`;
        i++;
        continue;
      }

      if (/^\s*([-*_])(\s*\1){2,}\s*$/.test(line)) {
        html += '<hr>';
        i++;
        continue;
      }

      if (/^\s*>/.test(line)) {
        const quote = [];
        while (i < lines.length && /^\s*>/.test(lines[i])) {
          quote.push(lines[i++].replace(/^\s*>\s?/, ''));
        }
        html += `<blockquote>${renderMarkdown(quote.join('\n'))}</blockquote>`;
        continue;
      }

      if (tableStart(i)) {
        const rows = [];
        while (i < lines.length && lines[i].includes('|')) rows.push(lines[i++]);
        html += renderTable(rows);
        continue;
      }

      if (listItem.test(line)) {
        const items = [];
        while (i < lines.length) {
          const match = lines[i].match(listItem);
          if (match) {
            items.push({
              indent: match[1].replace(/\t/g, '    ').length,
              ordered: Boolean(match[3]),
              start: Number(match[3] || 1),
              text: match[4]
            });
            i++;
          } else if (lines[i].trim() && /^\s{2,}/.test(lines[i]) && items.length) {
            // A wrapped continuation line belongs to the previous item.
            items[items.length - 1].text += ' ' + lines[i++].trim();
          } else {
            break;
          }
        }
        html += renderList(items);
        continue;
      }

      const paragraph = [];
      while (
        i < lines.length &&
        lines[i].trim() &&
        !/^\s*(```|~~~|>|#{1,6}\s)/.test(lines[i]) &&
        !listItem.test(lines[i]) &&
        !tableStart(i)
      ) {
        paragraph.push(lines[i++]);
      }
      if (!paragraph.length) paragraph.push(lines[i++]); // Always make progress.
      html +=`<p>${paragraph.map(renderInline).join('<br>')}</p>`;
    }

    return html;
  }

  window.SynapseMarkdown = { render: renderMarkdown, escape: esc };
})();
