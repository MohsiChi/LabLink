const workspace = document.querySelector('[data-demo]');
const action = document.querySelector('#demo-action');
const reset = document.querySelector('#demo-reset');
const isStudent = workspace.dataset.demo === 'student';
const demo = isStudent ? studentDemo() : staffDemo();
let step = 0;

function setField(name, value) {
  for (const field of workspace.querySelectorAll('[data-value="' + name + '"]')) {
    field.textContent = value;
  }
}

function render() {
  workspace.dataset.step = String(step);
  action.textContent = demo.actions[step] ?? '';
  action.hidden = step === demo.actions.length;
  demo.render(step);
}

action.addEventListener('click', (event) => {
  if (event.detail > 1 || step >= demo.actions.length) return;
  step += 1;
  demo.record?.(step);
  render();
  if (action.hidden) (demo.finishFocus ?? reset).focus({ preventScroll: true });
});

reset.addEventListener('click', () => {
  step = 0;
  demo.clear?.();
  render();
  action.focus({ preventScroll: true });
});

function studentDemo() {
  const events = document.querySelector('#demo-events');
  const empty = document.querySelector('#demo-empty');
  const timeFormat = new Intl.DateTimeFormat('en-GB', {
    timeZone: 'Asia/Hong_Kong',
    timeStyle: 'medium',
  });

  return {
    actions: ['Confirm reservation', 'Cancel reservation'],
    render(current) {
      setField('status', ['Ready', 'Confirmed', 'Cancelled'][current]);
      setField('booking', current === 0 ? '—' : 'LL-DEMO-1500');
      setField('availability', current === 1 ? 'Reserved for this slot' : 'Available');
      empty.hidden = current > 0;
    },
    record(current) {
      const event = document.createElement('li');
      const name = document.createElement('span');
      const time = document.createElement('time');
      const now = new Date();
      name.dataset.eventName = '';
      name.textContent = current === 1 ? 'Reservation confirmed' : 'Cancelled';
      time.dateTime = now.toISOString();
      time.textContent = timeFormat.format(now) + ' UTC+8';
      event.append(name, time);
      events.append(event);
    },
    clear() {
      events.replaceChildren();
    },
  };
}

if (new URLSearchParams(window.location.search).has('office')) {
  const officeScript = document.createElement('script');
  officeScript.src = 'https://appsforoffice.microsoft.com/lib/1/hosted/office.js';
  officeScript.addEventListener('load', () => window.Office.onReady());
  document.head.append(officeScript);
}

function staffDemo() {
  const returnPanel = document.querySelector('#return-panel');
  const ticketPanel = document.querySelector('#ticket-panel');
  const notice = document.querySelector('#return-notice');
  return {
    actions: ['Record damaged return', 'Open ticket details'],
    finishFocus: document.querySelector('#ticket-title'),
    render(current) {
      setField('status', current === 0 ? 'In use' : 'Completed');
      setField('returnTitle', current === 0 ? 'Record return' : 'Return recorded');
      returnPanel.hidden = current === 2;
      ticketPanel.hidden = current !== 2;
      notice.hidden = current !== 1;
    },
  };
}
