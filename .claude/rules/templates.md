---
paths:
  - "app/src/**/template/**"
  - "app/templates/**"
---

# Template rules

## Template Architecture

Templates use **custom rendering** (not Symfony's default `form(form)`) — each field is rendered individually with `form_row()`, `form_widget()`, `form_label()`, and `form_help()`.

**Twig namespaces** (configured in `config/packages/twig.yaml`):
- `@AppAdmin` → `src/Module/Admin/template/`
- `@AppUser` → `src/Module/User/template/`

**Template structure:**
```
Module/Admin/template/
├── layout.html.twig                    # Base layout, extends @EasyAdmin/layout.html.twig
├── dashboard.html.twig                 # Main dashboard, includes partials
├── dashboard/
│   ├── _employ_info.html.twig          # User info + balance sidebar
│   ├── _slack_integration_info.html.twig
│   ├── _my_team.html.twig             # Team avatars
│   ├── _upcoming_absences.html.twig
│   ├── _upcoming_birthdays.html.twig
│   ├── _upcoming_work_anniversaries.html.twig
│   └── component/_user_avatar.html.twig  # Reusable avatar macro
├── user/
│   └── profile_edit.html.twig          # User profile form (custom rendering)
├── settings/
│   └── edit.html.twig                  # App settings form
├── leave_request/
│   └── new.html.twig                   # New leave request page
├── component/
│   └── LeaveRequestForm.html.twig      # Symfony UX TwigComponent
└── calendar_view.html.twig
```

**Form rendering pattern** (used in `profile_edit.html.twig` and `settings/edit.html.twig`):
```twig
{# Text/date fields #}
<div class="field-text form-group">
    <div class="form-widget">
        {{ form_row(form.fieldName, {'attr': {'class': 'form-control'}}) }}
    </div>
</div>

{# Disabled/readonly date field with label + help #}
<div class="field-choice form-group">
    <div class="form-widget">
        {{ form_label(form.fieldName) }}
        {{ form_widget(form.fieldName, {'attr': {'class': 'form-control'}}) }}
    </div>
    <div class="form-text">{{ form_help(form.fieldName) }}</div>
</div>

{# Checkbox field #}
<div class="field-checkbox form-group">
    <div class="checkbox-large">
        {{ form_widget(form.fieldName) }}
        {{ form_label(form.fieldName) }}
    </div>
    <div class="form-text">{{ form_help(form.fieldName) }}</div>
</div>
```

**Reusable avatar macro** (`_user_avatar.html.twig`):
```twig
{% import "@AppAdmin/dashboard/component/_user_avatar.html.twig" as avatar %}
{{ avatar.userDtoAvatar(userDto) }}
```

## Dashboard Template Patterns

Dashboard sections follow consistent patterns:

```twig
<div class="panel panel-primary">
    <div class="panel-heading border-bottom mb-4 d-flex align-items-center pb-3">
        <div class="me-3">
            {# Bootstrap icon SVG #}
        </div>
        <h6 class="panel-title text-body-emphasis mb-0">
            {{ 'dashboard.[section].title'|trans(domain: 'admin') }}
        </h6>
    </div>
    <div class="panel-body card">
        <div class="card-body d-flex h-25">
            {% for userDto in users %}
                <div>
                    {{ avatar.userDtoAvatar(userDto) }}
                    <div class="w-100 pe-3 text-center text-secondary">
                        {{ userDto.[dateField]|date("m.d") }}
                        {# Additional info like years #}
                    </div>
                </div>
            {% endfor %}

            {% if users is empty %}
                <div class="alert alert-secondary w-100 text-center">
                    {{ 'dashboard.[section].no_upcoming'|trans(domain: 'admin') }}
                </div>
            {% endif %}
        </div>
    </div>
</div>
```

**Icons used**:
- Birthdays: `bi-cake2-fill`
- Work Anniversaries: `bi-trophy-fill`
- Leave Requests: `bi-calendar-event-fill`
