---
template: w4os-admin
w4os: settings_connection
cache_enable: false
visible: false
# The connection of the site to the grid, and the settings of its Robust: the parts the engine says for this page (x-admin), their fields set
# when the form is made
form:
  name: w4os-service
  classes: 'w4os-form w4os-service'
  fields:
    id: { type: hidden }
  buttons:
    - { type: submit, value: w4os.action_save, classes: 'btn-primary' }
  process:
    - w4os: service
---
