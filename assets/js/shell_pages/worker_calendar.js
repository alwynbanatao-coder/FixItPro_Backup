import '../disclosure_motion.js';

// Local calendar for the appointments authorized by worker/calendar.php.
export function mount(main) {
  const root = main.querySelector('#calendar');
  const data = main.querySelector('#workerCalendarEvents');
  if (!root || !data) throw new Error('Schedule content is incomplete');
  const events = JSON.parse(data.textContent).map(event => ({ ...event, date: new Date(event.start) }));
  const today = new Date();
  let shown = new Date(today.getFullYear(), today.getMonth(), 1);
  let mode = window.innerWidth < 700 ? 'list' : 'month';
  const weekday = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
  const monthName = new Intl.DateTimeFormat('en-PH', { month: 'long', year: 'numeric' });
  const dayName = new Intl.DateTimeFormat('en-PH', { weekday: 'short', month: 'short', day: 'numeric' });
  const timeName = new Intl.DateTimeFormat('en-PH', { hour: 'numeric', minute: '2-digit' });
  const sameDay = (a,b) => a.getFullYear()===b.getFullYear() && a.getMonth()===b.getMonth() && a.getDate()===b.getDate();
  const inMonth = event => event.date.getFullYear()===shown.getFullYear() && event.date.getMonth()===shown.getMonth();
  const el = (tag, className, label) => { const node=document.createElement(tag); if(className)node.className=className;if(label!==undefined)node.textContent=label;return node; };
  const eventLink = (event, compact=false) => {
    const end = event.end ? new Date(event.end) : null;
    const shift = end && !Number.isNaN(end.getTime())
      ? `${timeName.format(event.date)} – ${timeName.format(end)}`
      : timeName.format(event.date);
    const bookingId = event.bookingId || event.id;
    const location = [event.customerName, event.barangay].filter(Boolean).join(' · ');
    const full = [event.dayLabel, event.serviceTitle || event.title, shift, location, event.statusLabel].filter(Boolean).join(' · ');
    const singleDayLabel = `${timeName.format(event.date)} · ${event.title}`;
    const link = el(event.url ? 'a' : 'span', `worker-cal-event${compact ? ' is-compact' : ''}`);
    if (event.url) link.href = event.url;
    link.title = event.dayLabel ? full : singleDayLabel;
    link.setAttribute('aria-label', event.dayLabel ? full : singleDayLabel);
    link.style.setProperty('--worker-event-color', event.color || 'var(--color-primary)');
    if (event.dayLabel) link.dataset.status = event.status || '';

    if (compact && !event.dayLabel) {
      link.textContent = `${timeName.format(event.date)} · #${bookingId}`;
      return link;
    }

    if (compact) {
      link.append(
        el('span', 'worker-cal-event__shift', shift),
        el('span', 'worker-cal-event__day', event.dayLabel)
      );
      const status = el('span', `worker-cal-event__status is-${event.status || 'pending'}`, event.statusLabel || 'Pending');
      link.append(status);
      return link;
    }

    link.append(el('strong', `worker-cal-event__title${event.dayLabel ? '' : ' is-legacy'}`, event.dayLabel
      ? `${event.dayLabel} · ${event.serviceTitle || event.title}`
      : singleDayLabel));
    if (event.dayLabel) {
      link.append(el('span', 'worker-cal-event__meta', [shift, location].filter(Boolean).join(' · ')));
      link.append(el('span', `worker-cal-event__status is-${event.status || 'pending'}`, event.statusLabel || 'Pending'));
    }
    return link;
  };
  function render() {
    root.replaceChildren();
    const toolbar=el('div','worker-cal-toolbar');
    const controls=el('div','worker-cal-controls');
    const prev=el('button','btn btn-outline btn-sm','‹');prev.type='button';prev.setAttribute('aria-label','Previous month');
    const next=el('button','btn btn-outline btn-sm','›');next.type='button';next.setAttribute('aria-label','Next month');
    const title=el('h2','',monthName.format(shown));
    const todayButton=el('button','btn btn-outline btn-sm','Today');todayButton.type='button';
    prev.addEventListener('click',()=>{shown=new Date(shown.getFullYear(),shown.getMonth()-1,1);render()});
    next.addEventListener('click',()=>{shown=new Date(shown.getFullYear(),shown.getMonth()+1,1);render()});
    todayButton.addEventListener('click',()=>{shown=new Date(today.getFullYear(),today.getMonth(),1);render()});
    controls.append(prev,next,title);toolbar.append(controls,todayButton);
    const switcher=el('div','worker-cal-switch');switcher.setAttribute('role','group');switcher.setAttribute('aria-label','Calendar view');
    for(const [value,label] of [['month','Month'],['list','List']]){const button=el('button','btn btn-sm '+(mode===value?'btn-primary':'btn-outline'),label);button.type='button';button.setAttribute('aria-pressed',String(mode===value));button.addEventListener('click',()=>{mode=value;render()});switcher.append(button)}
    toolbar.append(switcher);root.append(toolbar);
    if(mode==='list') {
      const list=el('div','worker-cal-list');
      const matching=events.filter(inMonth).sort((a,b)=>a.date-b.date);
      if(!matching.length) list.append(el('p','worker-cal-empty','No appointments this month. Use the arrows to check another month.'));
      for(const event of matching){const row=el('div','worker-cal-list-row');row.append(el('time','',dayName.format(event.date)),eventLink(event));list.append(row)}
      root.append(list);return;
    }
    const grid=el('div','worker-cal-grid');grid.setAttribute('role','grid');grid.setAttribute('aria-label',monthName.format(shown));
    for(const name of weekday)grid.append(el('div','worker-cal-weekday',name));
    const first=new Date(shown.getFullYear(),shown.getMonth(),1);
    const start=new Date(first.getFullYear(),first.getMonth(),1-first.getDay());
    const daysInMonth=new Date(shown.getFullYear(),shown.getMonth()+1,0).getDate();
    const cells=Math.ceil((first.getDay()+daysInMonth)/7)*7;
    for(let i=0;i<cells;i++){
      const date=new Date(start.getFullYear(),start.getMonth(),start.getDate()+i);
      const cell=el('div','worker-cal-day'+(date.getMonth()!==shown.getMonth()?' is-outside':'')+(sameDay(date,today)?' is-today':''));
      cell.append(el('span','worker-cal-date',String(date.getDate())));
      for(const event of events.filter(item=>sameDay(item.date,date)))cell.append(eventLink(event,true));
      grid.append(cell);
    }
    root.append(grid);
  }
  render();
  const detachDisclosures = window.FixItDisclosureMotion.enhanceDetails(main);
  return () => { detachDisclosures(); root.replaceChildren(); };
}
