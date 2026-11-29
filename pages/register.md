---
template: default
w4os: register
cache_enable: false
visible: false
form:
  name: w4os-register
  classes: w4os-form
  # Its fields are the engine's (x-account, register), set when the form is made, after this one
  fields:
    # Invisible to people: a bot that fills it is refused (the honeypot of the Form plugin)
    honeypot:
      type: honeypot
  buttons:
    - { type: submit, value: w4os.register_button, classes: 'button primary' }
  process:
    - w4os: register
---
