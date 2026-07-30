/**
 * <copy-text>
 * This element creates a copy to clipboard button that copies the
 * text provided by the copy-value attribute to the clipboard
 * via the Clipboard API
 */
const clipboardIcon = `
    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="var(--button-color)" class="bi bi-clipboard copy-primary" viewBox="0 0 16 16">
        <path d="M4 1.5H3a2 2 0 0 0-2 2V14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V3.5a2 2 0 0 0-2-2h-1v1h1a1 1 0 0 1 1 1V14a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1V3.5a1 1 0 0 1 1-1h1z"/>
        <path d="M9.5 1a.5.5 0 0 1 .5.5v1a.5.5 0 0 1-.5.5h-3a.5.5 0 0 1-.5-.5v-1a.5.5 0 0 1 .5-.5zm-3-1A1.5 1.5 0 0 0 5 1.5v1A1.5 1.5 0 0 0 6.5 4h3A1.5 1.5 0 0 0 11 2.5v-1A1.5 1.5 0 0 0 9.5 0z"/>
    </svg>`;

const clipboardCheckIcon = `
    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="var(--button-color)" class="bi bi-clipboard-check copy-success" viewBox="0 0 16 16">
        <path fill-rule="evenodd" d="M10.854 7.146a.5.5 0 0 1 0 .708l-3 3a.5.5 0 0 1-.708 0l-1.5-1.5a.5.5 0 1 1 .708-.708L7.5 9.793l2.646-2.647a.5.5 0 0 1 .708 0"/>
        <path d="M4 1.5H3a2 2 0 0 0-2 2V14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V3.5a2 2 0 0 0-2-2h-1v1h1a1 1 0 0 1 1 1V14a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1V3.5a1 1 0 0 1 1-1h1z"/>
        <path d="M9.5 1a.5.5 0 0 1 .5.5v1a.5.5 0 0 1-.5.5h-3a.5.5 0 0 1-.5-.5v-1a.5.5 0 0 1 .5-.5zm-3-1A1.5 1.5 0 0 0 5 1.5v1A1.5 1.5 0 0 0 6.5 4h3A1.5 1.5 0 0 0 11 2.5v-1A1.5 1.5 0 0 0 9.5 0z"/>
    </svg>`

class copyText extends HTMLElement {
    constructor() {
        super();
        
        // no API → render nothing  
        if (!navigator.clipboard) return;         
        
        const shadow = this.attachShadow({ mode: 'open'});
        shadow.innerHTML = `
            <style>
                :host {
                    display: inline-block;
                    --button-color: light-dark(#6c757d, #f8f9fa);
                    --button-background: light-dark(#ced4da5d, #dee2e65d);
                }
                button {
                    padding: 3px 2px 4px 2px;
                    margin: 1px;
                    border: none;
                    border-radius: 5px;
                    cursor: pointer;
                    background: none;
                    font-size: 0.85rem;
                    colour: var(--button-color);
                    transition: box-shadow 0.2s, background-color 0.2s;
                    position: relative;
                    display: inline-flex;
                    align-items: center;
                    justify-content: center;
                    overflow: hidden;
                }
                button:hover {
                    box-shadow: 0 0 1px 1px var(--button-color);
                    background-color: var(--button-background);
                }
                button svg {
                    transition: opacity 0.5s ease-out, transform 0.5s ease;
                    opacity: 1;
                    transform: scale(1);
                }
                button.copied .copy-primary {
                    opacity: 0;
                    pointer-events: none;
                }
                button .copy-success {
                    position: absolute;
                    opacity: 0;
                    transform: scale(0.8);
                    pointer-events: none;
                }
                button.copied .copy-success {
                    opacity: 1;
                    transform: scale(1);
                }
            </style>

            <button type="button" title="Copy to clipboard">
                ${clipboardIcon}
                ${clipboardCheckIcon}
            </button>
        `;

    }

    connectedCallback() {
        this.copyButton = this.shadowRoot.querySelector('button');
        this.copyButton.addEventListener('click', (e) => {
            this.copyToClipboard(e);
        });
    }  

    async copyToClipboard(event) {
        const copyValue = this.getAttribute('copy-value');
        const buttonElement = event.currentTarget;

        if (copyValue) {
            try {
                buttonElement.disabled = true;
                await navigator.clipboard.writeText(copyValue);
                buttonElement.classList.add('copied');
                setTimeout(() => {
                    buttonElement.classList.remove('copied');
                    buttonElement.disabled = false;
                }, 3000);
            } catch(e) {
                console.error(e.message);
            }
        }
    }

};

customElements.define('copy-text', copyText);
