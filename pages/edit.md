---
template: w4os-admin
w4os: item
cache_enable: false
visible: false
# The avatar of the engine this page shows (?avatar=<UUID>), as every item: its type, the page of its list, the parameter of its
# address; its fields and its form the engine's (x-form of the avatars), as in w4os-wp
w4os_item:
  type: avatars
  list: manage
  param: avatar
  # The links of its header: its profile page (the address the engine gives)
  links:
    - { key: action_view, attribute: profilePage, id: w4os-view-profile }
form:
  name: w4os-item
  classes: 'w4os-form w4os-form-item'
  # Its fields are the engine's (x-form), set when the form is
  fields: {}
  buttons:
    - { type: submit, value: w4os.save_button, classes: 'btn-primary' }
  process:
    - w4os: item
---
