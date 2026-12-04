/* Enhance consent search and review without replacing the native form. */
(() => {
  const form = document.getElementById('on-my-behalf-consent-form')
  if (form && window.wp?.i18n) {
    const { __, _n, sprintf } = window.wp.i18n
    const numbers = new Intl.NumberFormat(document.documentElement.lang || undefined)
    const choose = form.querySelector('[data-on-my-behalf-choose]')
    const review = form.querySelector('[data-on-my-behalf-review]')
    const reviewed = form.querySelector('[data-on-my-behalf-reviewed-abilities]')
    const reviewHeading = review.querySelector('h2')
    const reviewDescription = review.querySelector('[data-on-my-behalf-review-description]')
    const reviewEmpty = review.querySelector('[data-on-my-behalf-review-empty]')
    const search = form.querySelector('[data-on-my-behalf-search]')
    const results = form.querySelector('[data-on-my-behalf-results]')
    const decision = form.querySelector('[data-on-my-behalf-decision]')
    const count = decision.querySelector('[data-on-my-behalf-selection-count]')
    const afterApproval = decision.querySelector('[data-on-my-behalf-after-approval]')
    const name = form.querySelector('[data-on-my-behalf-name]')
    const approve = form.querySelector('[value="approve"]')
    const reviewButton = form.querySelector('[data-on-my-behalf-review-button]')
    let reviewing = false
    const groups = [...form.querySelectorAll('[data-on-my-behalf-group]')].map(node => ({
      node,
      choices: [...node.querySelectorAll('[data-on-my-behalf-action]')].map(node => ({
        node,
        input: node.querySelector('[data-on-my-behalf-choice]'),
        copy: node.querySelector('[data-on-my-behalf-choice-copy]'),
        text: node.textContent.toLocaleLowerCase()
      }))
    }))
    const choices = groups.flatMap(group => group.choices)
    const selected = () => choices.filter(choice => choice.input.checked)
    const preset = form.querySelector('[data-on-my-behalf-preset]')
    const addPreset = preset?.querySelector('[data-on-my-behalf-add-preset]')
    const presetSelect = preset?.querySelector('[data-on-my-behalf-preset-select]')
    const presetDescription = preset?.querySelector('[data-on-my-behalf-preset-description]')
    const presetSource = () => presetSelect ? presetSelect.selectedOptions[0] : addPreset
    const unselectedPresetChoices = () => {
      const ids = new Set((presetSource()?.dataset.abilities || '').split(' '))
      return choices.filter(({ input }) => !input.checked && ids.has(input.value))
    }
    const updatePreset = () => {
      if (!addPreset) return
      const total = unselectedPresetChoices().length
      // Core styles aria-disabled buttons. Keep focus when the user's click selects the last ability.
      addPreset.setAttribute('aria-disabled', String(total === 0))
      if (presetSelect) {
        const description = presetSource()?.dataset.description || ''
        if (presetDescription.textContent !== description) presetDescription.textContent = description
        addPreset.disabled = !presetSelect.value
        if (!presetSelect.value) {
          addPreset.textContent = __('Add abilities', 'on-my-behalf-mcp-access')
        } else if (total === 0) {
          addPreset.textContent = __('All preset abilities selected', 'on-my-behalf-mcp-access')
        } else {
          /* translators: %s: Number of additional abilities this preset will select. */
          addPreset.textContent = sprintf(
            _n('Add %s ability', 'Add %s abilities', total, 'on-my-behalf-mcp-access'),
            numbers.format(total)
          )
        }
      }
    }
    const updateDecision = () => {
      const total = selected().length
      if (reviewing && decision.parentNode !== form) form.append(decision)
      if (!reviewing && results && decision.parentNode === form) results.after(decision)
      choose.hidden = reviewing
      review.hidden = !reviewing
      reviewButton.hidden = reviewing
      approve.hidden = !reviewing
      approve.disabled = !reviewing
      name.hidden = !reviewing
      afterApproval.hidden = !reviewing
      reviewHeading.textContent = total === 0 ? __('Review connection', 'on-my-behalf-mcp-access') : __('Review selected abilities', 'on-my-behalf-mcp-access')
      reviewEmpty.hidden = total !== 0
      reviewDescription.hidden = total === 0
      reviewed.hidden = total === 0
      /* translators: %s: number of selected abilities. */
      reviewButton.textContent = total === 0 ? __('Review connection', 'on-my-behalf-mcp-access') : sprintf(_n('Review %s selected ability', 'Review %s selected abilities', total, 'on-my-behalf-mcp-access'), numbers.format(total))
      /* translators: %s: number of selected abilities. */
      approve.textContent = total === 0 ? __('Approve without abilities', 'on-my-behalf-mcp-access') : sprintf(_n('Approve %s ability', 'Approve %s abilities', total, 'on-my-behalf-mcp-access'), numbers.format(total))
      /* translators: %s: number of selected abilities. */
      const message = total === 0 ? __('No abilities selected.', 'on-my-behalf-mcp-access') : sprintf(_n('%s ability selected.', '%s abilities selected.', total, 'on-my-behalf-mcp-access'), numbers.format(total))
      if (count.textContent !== message) count.textContent = message
      updatePreset()
    }
    const filter = () => {
      const term = search.value.trim().toLocaleLowerCase()
      let visible = 0
      groups.forEach((group) => {
        let matches = 0
        group.choices.forEach((choice) => {
          choice.node.hidden = !choice.text.includes(term)
          if (!choice.node.hidden) ++matches
        })
        visible += matches
        group.node.hidden = matches === 0
      })
      /* translators: %s: number of matching abilities. */
      results.textContent = term ? sprintf(_n('%s matching ability.', '%s matching abilities.', visible, 'on-my-behalf-mcp-access'), numbers.format(visible)) : ''
    }
    if (search) {
      form.querySelector('[data-on-my-behalf-filter]').hidden = false
      search.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') event.preventDefault()
      })
      search.addEventListener('input', filter)
      filter()
    }
    form.addEventListener('change', (event) => {
      if (event.target.matches('[data-on-my-behalf-choice]')) updateDecision()
    })
    if (addPreset) {
      presetSelect?.addEventListener('change', updatePreset)
      addPreset.addEventListener('click', () => {
        const additions = unselectedPresetChoices()
        if (additions.length === 0) return
        additions.forEach(({ input }) => { input.checked = true })
        updateDecision()
      })
      preset.hidden = false
    }
    reviewButton.addEventListener('click', () => {
      const items = selected().map(({ copy }) => {
        const item = document.createElement('li')
        item.append(copy.querySelector('label strong').cloneNode(true))
        copy.querySelectorAll('p').forEach((paragraph) => {
          const detail = paragraph.cloneNode(true)
          detail.removeAttribute('id')
          item.append(detail)
        })
        return item
      })
      reviewed.replaceChildren(...items)
      reviewing = true
      updateDecision()
      reviewHeading.focus()
    })
    form.querySelector('[data-on-my-behalf-edit]').addEventListener('click', () => {
      reviewing = false
      updateDecision()
      choose.querySelector('h2').focus()
    })
    name.querySelector('input').addEventListener('keydown', (event) => {
      // Typing the optional label is not an approval.
      if (event.key === 'Enter') event.preventDefault()
    })
    form.addEventListener('formdata', ({ formData }) => {
      if (formData.get('decision') !== 'approve') return
      const ids = formData.getAll('abilities[]')
      formData.delete('abilities[]')
      formData.set('selected_abilities', JSON.stringify(ids))
      // Keep Approve last so truncated form input cannot approve an incomplete selection.
      formData.delete('decision')
      formData.set('decision', 'approve')
    })
    window.addEventListener('pageshow', () => {
      reviewing = false
      if (search) filter()
      updateDecision()
    })
    updateDecision()
  }

  // Use the same core clipboard and announcement facilities as native Profile/Site Health.
  const card = document.querySelector('.on-my-behalf-connection-card')
  if (!card || typeof window.ClipboardJS !== 'function') return
  const buttons = card.querySelectorAll('[data-on-my-behalf-copy]')
  const fieldFor = (button) => document.getElementById(button.dataset.onMyBehalfCopy)
  const copyErrors = new WeakMap()
  buttons.forEach((button) => {
    button.hidden = false
    const label = button.textContent
    button.addEventListener('blur', () => { button.textContent = label })
  })
  const clipboard = new window.ClipboardJS(buttons, {
    // Read the native field's value even when its disclosure is closed.
    text: (button) => fieldFor(button).value
  })
  clipboard.on('success', (event) => {
    event.clearSelection()
    copyErrors.get(event.trigger)?.remove()
    event.trigger.textContent = event.trigger.dataset.onMyBehalfCopied
    window.wp.a11y.speak(event.trigger.dataset.onMyBehalfCopied)
  })
  clipboard.on('error', (event) => {
    const disclosure = fieldFor(event.trigger).closest('details')
    if (disclosure) disclosure.open = true
    const message = copyErrors.get(event.trigger) ?? document.createElement('p')
    message.className = 'description'
    message.textContent = event.trigger.dataset.onMyBehalfCopyError
    copyErrors.set(event.trigger, message)
    event.trigger.after(message)
    window.wp.a11y.speak(message.textContent)
  })
})()
