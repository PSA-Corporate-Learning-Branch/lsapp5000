


/**
 * Add show/hide functionality to all selected elements.
 * 
 * To apply, add the "data-show" attribute to the parent element.
 * Optionally, you can provide the max height to use in px.
 */
export function applyShowHide() {
    // find all elements with the data-show attribute
    const parentElements = document.querySelectorAll('[data-show]');

    // check for prefers reduced motion
    let prefersReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches === true || window.matchMedia(`(prefers-reduced-motion: reduce)`) === true;

    for (const parentElement of parentElements) {
        
        // capture the total height of the element
        const fullHeight = parentElement.clientHeight;
        // Set default max height
        let setMaxHeight = '120';
        // get the provided height if exists
        const inputHeight = parentElement.dataset.show;
        
        // initial checks and set height if provided
        if (inputHeight !== '') {
            if (fullHeight < inputHeight) {
                continue;
            } else {
                setMaxHeight = inputHeight;
            }
        } else {
            if (fullHeight < setMaxHeight) {
                continue;
            } 
        }

        // set the transition speed a base amount plus an amount based on the height change
        let transitionSpeed = (((fullHeight - setMaxHeight) / 1000) + 0.3).toPrecision(2);
        
        if (prefersReducedMotion) {
            transitionSpeed = 0;
        }
        
        // create a container for the content
        const content = document.createElement('div');
        content.className = 'container m-0 p-0';
        content.style.transition = `max-height ${transitionSpeed}s ease-in-out`;
        content.style.overflow = 'hidden';
        content.style.maxHeight = `${setMaxHeight}px`;
        for (const childElement of [...parentElement.children]) {
            content.appendChild(childElement);
        }
        parentElement.appendChild(content);
    
        // create show more link
        const showMore = document.createElement('a');
        showMore.textContent = 'Show more';
        showMore.href = '#';
        showMore.style.display = 'inline';
        showMore.className = 'small';
        showMore.addEventListener('click', (e) => {
            e.preventDefault();
            content.style.maxHeight = `${fullHeight}px`;
            showMore.style.display = 'none';
            showLess.style.display = 'inline';
        })
        parentElement.appendChild(showMore);
        
        // create show less link
        const showLess = document.createElement('a');
        showLess.textContent = 'Show less';
        showLess.href = '#';
        showLess.style.display = 'none';
        showLess.className = 'small';
        showLess.addEventListener('click', (e) => {
            e.preventDefault();
            content.style.maxHeight = `${setMaxHeight}px`;
            showLess.style.display = 'none';
            showMore.style.display = 'inline';
        })
        parentElement.appendChild(showLess);

    }
    
}

