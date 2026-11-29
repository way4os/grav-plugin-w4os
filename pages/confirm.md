---
template: default
w4os: confirm
cache_enable: false
visible: false
form:
  name: w4os-resend
  classes: w4os-form
  # Its fields are the engine's (x-account, the resend of confirm), set when the form is made
  fields: {}
  buttons:
    - { type: submit, value: w4os.resend_button, classes: 'button' }
  process:
    - w4os: resend
---
