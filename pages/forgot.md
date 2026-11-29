---
template: default
w4os: forgot
cache_enable: false
visible: false
form:
  name: w4os-forgot
  classes: w4os-form
  # Its fields are the engine's (x-account, forgot), set when the form is made
  fields: {}
  buttons:
    - { type: submit, value: w4os.forgot_button, classes: 'button primary' }
  process:
    - w4os: forgot
---
