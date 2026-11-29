---
template: default
w4os: reset
cache_enable: false
visible: false
form:
  name: w4os-reset
  classes: w4os-form
  # Its fields are the engine's (x-account, reset), set when the form is made: the token of the link, the new password twice
  fields: {}
  buttons:
    - { type: submit, value: w4os.reset_button, classes: 'button primary' }
  process:
    - w4os: reset
---
