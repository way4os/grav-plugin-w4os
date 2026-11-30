---
template: default
w4os: account
cache_enable: false
visible: false
# The avatar signed in changes its own here (x-list pages.mine of the avatars): the form of the item, the engine's (x-form), as the
# avatar sees it, as in w4os-wp
w4os_item:
  type: avatars
  own: true
  page: mine
forms:
  w4os-item:
    classes: 'w4os-form w4os-form-profile'
    # Its fields are the engine's (x-form), set when the form is
    fields: {}
    buttons:
      - { type: submit, value: w4os.save_button, classes: 'button primary' }
    process:
      - w4os: item
---
