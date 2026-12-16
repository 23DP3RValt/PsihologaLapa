<script setup>
import { ref, reactive, computed, onMounted, onBeforeUnmount } from 'vue'
import FullCalendar from '@fullcalendar/vue3'
import lvLocale from '@fullcalendar/core/locales/lv'
import dayGridPlugin from '@fullcalendar/daygrid'
import interactionPlugin from '@fullcalendar/interaction'
import { calendarEventClassNames, renderCalendarEvent } from '@/utils/calendarEvents'
import api from '@/services/api'

const authData = JSON.parse(localStorage.getItem('authUser') || '{}')
const psychologist = authData.user || {}
const events = ref([])
const pendingEvents = computed(() => events.value.filter((event) => event.booking_status === 'pending'))
const reviewingEvents = ref([])
const reviewError = ref('')
const showEventModal = ref(false)
const selectedDate = ref('')
const eventFormError = ref('')
const isSavingEvent = ref(false)
let eventsRefreshInterval
const form = reactive({
  title: '',
  event_type: 'konsultacija',
  startTime: '',
  endTime: '',
  description: '',
  color: '#3498db'
})

const timePattern = /^([01]\d|2[0-3]):[0-5]\d$/

function isValidTime(value) {
  return timePattern.test(value)
}

function combineDateTime(date, time) {
  return date && time ? `${date}T${time}` : ''
}

function formatEventDate(start, end) {
  const startParts = start?.match(/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}:\d{2})/)
  const endParts = (end || start)?.match(/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}:\d{2})/)
  if (!startParts || !endParts) return '—'

  const startDate = startParts.slice(1, 4).join('/')
  const endDate = endParts.slice(1, 4).join('/')
  const endLabel = startDate === endDate ? endParts[4] : `${endDate} ${endParts[4]}`
  return `${startDate} ${startParts[4]}–${endLabel}`
}

const calendarOptions = ref({
  plugins: [dayGridPlugin, interactionPlugin],
  initialView: 'dayGridWeek',
  locale: lvLocale,
  firstDay: 1,
  height: 'auto',
  eventContent: renderCalendarEvent,
  eventClassNames: calendarEventClassNames,
  eventTimeFormat: {
    hour: '2-digit',
    minute: '2-digit',
    hour12: false
  },
  editable: true,
  selectable: true,
  events: [],
  headerToolbar: {
    left: 'prev,next today',
    center: 'title',
    right: ''
  },
  dateClick: (info) => {
    openEventModal(info.dateStr)
  },
  eventClick: async (info) => {
    const event = info.event
    if (window.confirm('Dzēst šo notikumu?')) {
      try {
        await api.delete(`/events/${event.id}`)
        await loadEvents()
      } catch (e) {
        console.error('Delete failed:', e.response?.data || e.message)
        alert('Neizdevās dzēst notikumu.')
      }
    }
  },
  eventDrop: async (info) => {
    await updateEventTime(info.event)
  },
  eventResize: async (info) => {
    await updateEventTime(info.event)
  }
})

const totalEvents = computed(() => events.value.length)
const bookedEvents = computed(() => events.value.filter((event) => event.booking_status === 'approved' && event.is_booked).length)
const openEvents = computed(() => events.value.filter((event) => !event.is_booked).length)
const selectedDateLabel = computed(() => {
  if (!selectedDate.value) return ''

  const [year, month, day] = selectedDate.value.split('-').map(Number)
  return new Date(year, month - 1, day).toLocaleDateString('lv-LV', {
    weekday: 'long',
    year: 'numeric',
    month: 'long',
    day: 'numeric'
  })
})

function openEventModal(date) {
  selectedDate.value = date.slice(0, 10)
  eventFormError.value = ''
  Object.assign(form, {
    title: '',
    event_type: 'konsultacija',
    startTime: '',
    endTime: '',
    description: '',
    color: '#3498db'
  })
  showEventModal.value = true
}

function closeEventModal() {
  if (isSavingEvent.value) return
  showEventModal.value = false
  eventFormError.value = ''
}

async function loadEvents() {
  try {
    events.value = await api.get('/events')
    calendarOptions.value.events = events.value.map((event) => ({
      id: String(event.id),
      title: `${event.title} (${event.event_type === 'petijums' ? 'Pētījums' : 'Konsultācija'})`,
      start: event.start,
      end: event.end || event.start,
      color: event.is_booked ? '#198754' : event.color || '#21A5AE',
      extendedProps: {
        event_type: event.event_type,
        is_booked: event.is_booked,
        client_name: event.client_name || null,
        description: event.description || ''
      }
    }))
  } catch (e) {
    console.error('Could not load events:', e.response?.data || e.message)
  }
}

async function updateEventTime(event) {
  const id = event.id
  const start = event.startStr || (event.start ? event.start.toISOString().slice(0, 19) : null)
  const end = event.endStr || (event.end ? event.end.toISOString().slice(0, 19) : start)
  try {
    await api.put(`/events/${id}`, { start, end })
    await loadEvents()
  } catch (e) {
    console.error('Failed to update event time:', e.response?.data || e.message)
    alert('Neizdevās atjaunināt notikuma laiku.')
  }
}

async function createEvent() {
  eventFormError.value = ''
  if (!form.title.trim() || !selectedDate.value || !form.startTime || !form.endTime) {
    eventFormError.value = 'Lūdzu aizpildi nosaukumu un sākuma un beigu laiku.'
    return
  }

  if (!isValidTime(form.startTime) || !isValidTime(form.endTime)) {
    eventFormError.value = 'Laiku ievadi 24h formātā, piemēram, 09:30 vai 17:45.'
    return
  }

  const start = combineDateTime(selectedDate.value, form.startTime)
  const end = combineDateTime(selectedDate.value, form.endTime)
  if (new Date(end) <= new Date(start)) {
    eventFormError.value = 'Beigu laikam jābūt vēlākam par sākuma laiku.'
    return
  }

  isSavingEvent.value = true
  try {
    await api.post('/events', {
      title: form.title.trim(),
      event_type: form.event_type,
      start,
      end,
      description: form.description,
      color: form.color
    })

    showEventModal.value = false
    await loadEvents()
  } catch (e) {
    console.error('Failed to create event:', e.response?.data || e.message)
    eventFormError.value = 'Neizdevās pievienot notikumu: ' + (e.response?.data?.error || e.message)
  } finally {
    isSavingEvent.value = false
  }
}

async function reviewBooking(id, decision) {
  if (reviewingEvents.value.includes(id)) return
  reviewingEvents.value.push(id)
  reviewError.value = ''
  try {
    await api.post(`/events/${id}/review`, { decision })
    await loadEvents()
  } catch (e) {
    reviewError.value = e.response?.data?.error || e.message || 'Neizdevās izskatīt pieteikumu.'
  } finally {
    reviewingEvents.value = reviewingEvents.value.filter((eventId) => eventId !== id)
  }
}

async function removeEvent(id) {
  if (!window.confirm('Vai tiešām vēlies dzēst šo notikumu?')) {
    return
  }

  try {
    await api.delete(`/events/${id}`)
    await loadEvents()
  } catch (e) {
    console.error('Delete failed:', e.response?.data || e.message)
    alert('Neizdevās dzēst notikumu.')
  }
}

onMounted(() => {
  loadEvents()
  eventsRefreshInterval = window.setInterval(loadEvents, 30000)
  window.addEventListener('focus', loadEvents)
})

onBeforeUnmount(() => {
  window.clearInterval(eventsRefreshInterval)
  window.removeEventListener('focus', loadEvents)
})
</script>

<template>
  <section class="dashboard">
    <div class="card dashboard-card">
      <p class="eyebrow">Psihologa pārvaldības lapa</p>
      <h1>Sveicināts, {{ psychologist.name || 'psiholog' }}</h1>
      <p class="lead">
        Šeit vari pievienot jaunas konsultācijas vai pētījumus, un klienti var pieteikties tiem.
      </p>

      <div class="details">
        <p><strong>E-pasts:</strong> {{ psychologist.email || '-' }}</p>
        <p><strong>Specializācija:</strong> {{ psychologist.specialization || '-' }}</p>
        <p><strong>Bio:</strong> {{ psychologist.bio || 'Nav pievienots apraksts.' }}</p>
        <p><strong>Izveidotie notikumi:</strong> {{ totalEvents }}</p>
        <p><strong>Brīvie laiki:</strong> {{ openEvents }}</p>
        <p><strong>Aizņemtie laiki:</strong> {{ bookedEvents }}</p>
      </div>
      <div class="details">
        <p><strong>Klientu pārvaldība:</strong>
          <router-link class="secondary-link" to="/psihologs/clients">Atvērt klientu lapu</router-link>
        </p>
      </div>
    </div>

    <section class="card approvals-card" aria-labelledby="approvals-title">
      <h2 id="approvals-title">Nodarbību apstiprināšana</h2>
      <p v-if="reviewError" class="form-error" role="alert">{{ reviewError }}</p>
      <p v-if="!pendingEvents.length">Nav pieteikumu, kas gaida apstiprinājumu.</p>
      <div v-else class="approval-list">
        <article v-for="event in pendingEvents" :key="event.id" class="approval-item">
          <h3>{{ event.title }}</h3>
          <p>{{ event.event_type === 'petijums' ? 'Pētījums' : 'Konsultācija' }} · {{ formatEventDate(event.start, event.end) }}</p>
          <p><strong>Klients:</strong> {{ event.client_name || 'Nav norādīts' }}</p>
          <p><strong>Klienta piezīme:</strong> {{ event.client_note || 'Nav piezīmes' }}</p>
          <div class="approval-actions">
            <button type="button" class="approve-button" :disabled="reviewingEvents.includes(event.id)" @click="reviewBooking(event.id, 'approved')">Apstiprināt</button>
            <button type="button" :disabled="reviewingEvents.includes(event.id)" @click="reviewBooking(event.id, 'rejected')">Noraidīt</button>
          </div>
        </article>
      </div>
    </section>

    <div class="card calendar-card">
      <h2>Kalendārs</h2>
      <p>Klikšķini uz datuma, lai pievienotu jaunu konsultāciju vai pētījumu.</p>
      <FullCalendar :options="calendarOptions" />
    </div>

    <div v-if="showEventModal" class="event-modal-backdrop" @click.self="closeEventModal">
      <section
        class="event-modal"
        role="dialog"
        aria-modal="true"
        aria-labelledby="event-modal-title"
      >
        <button
          type="button"
          class="modal-close"
          aria-label="Aizvērt"
          :disabled="isSavingEvent"
          @click="closeEventModal"
        >×</button>
        <h2 id="event-modal-title">Pievienot jaunu notikumu</h2>
        <p class="selected-date">Datums: {{ selectedDateLabel }}</p>
        <div class="form-row">
          <label for="event-title">Nosaukums</label>
          <input id="event-title" v-model="form.title" required placeholder="Piem., Konsultācija ar klientu" />
        </div>
        <div class="form-row">
          <label for="event-type">Veids</label>
          <select id="event-type" v-model="form.event_type">
            <option value="konsultacija">Konsultācija</option>
            <option value="petijums">Pētījums</option>
          </select>
        </div>
        <div class="form-row">
          <label for="event-start-time">Sākuma laiks</label>
          <input
            id="event-start-time"
            v-model.trim="form.startTime"
            required
            type="text"
            inputmode="numeric"
            pattern="([01][0-9]|2[0-3]):[0-5][0-9]"
            placeholder="09:30"
          />
        </div>
        <div class="form-row">
          <label for="event-end-time">Beigu laiks</label>
          <input
            id="event-end-time"
            v-model.trim="form.endTime"
            required
            type="text"
            inputmode="numeric"
            pattern="([01][0-9]|2[0-3]):[0-5][0-9]"
            placeholder="10:30"
          />
        </div>
        <div class="form-row">
          <label for="event-description">Apraksts</label>
          <textarea id="event-description" v-model="form.description" placeholder="Papildus informācija"></textarea>
        </div>
        <div class="form-row">
          <label for="event-color">Krāsa</label>
          <input id="event-color" v-model="form.color" type="color" />
        </div>
        <p v-if="eventFormError" class="form-error" role="alert">{{ eventFormError }}</p>
        <div class="modal-actions">
          <button type="button" class="cancel-button" :disabled="isSavingEvent" @click="closeEventModal">
            Atcelt
          </button>
          <button type="button" :disabled="isSavingEvent" @click="createEvent">
            {{ isSavingEvent ? 'Saglabā...' : 'Saglabāt notikumu' }}
          </button>
        </div>
      </section>
    </div>

    <div class="card table-card">
      <h2>Notikumu saraksts</h2>
      <div class="table-frame" tabindex="0" role="region" aria-label="Notikumu saraksts">
      <table>
        <thead>
          <tr>
            <th>#</th>
            <th>Nosaukums</th>
            <th>Veids</th>
            <th>Datums</th>
            <th>Status</th>
            <th>Klients</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="event in events" :key="event.id">
            <td data-label="#">{{ event.id }}</td>
            <td data-label="Nosaukums">{{ event.title }}</td>
            <td data-label="Veids">{{ event.event_type === 'petijums' ? 'Pētījums' : 'Konsultācija' }}</td>
            <td data-label="Datums">{{ formatEventDate(event.start, event.end) }}</td>
            <td data-label="Statuss">{{ event.booking_status === 'pending' ? 'Gaida apstiprinājumu' : event.is_booked ? 'Apstiprināts' : 'Brīvs' }}</td>
            <td data-label="Klients">{{ event.client_name || '-' }}</td>
            <td data-label=""><button class="delete-button" @click="removeEvent(event.id)">Dzēst</button></td>
          </tr>
          <tr v-if="events.length === 0">
            <td colspan="7">Nav pievienotu pasākumu.</td>
          </tr>
        </tbody>
      </table>
      </div>
    </div>
  </section>
</template>

<style scoped>
.dashboard {
  min-height: calc(100vh - 80px);
  display: grid;
  gap: 24px;
  padding: 100px 24px 48px;
  background: linear-gradient(180deg, #f7fbff 0%, #eef7ff 100%);
}

.dashboard-card,
.approvals-card,
.table-card,
.calendar-card,
.event-modal {
  width: min(100%, 1100px);
  padding: 28px;
  border-radius: 24px;
  background: white;
  box-shadow: 0 18px 45px rgba(34, 85, 179, 0.12);
}

.calendar-card {
  display: grid;
  gap: 16px;
}

.approval-list {
  display: grid;
  gap: 16px;
  max-height: 60vh;
  overflow: auto;
  margin-top: 16px;
}

.approval-item {
  padding: 18px;
  border: 1px solid #e5eaf0;
  border-radius: 14px;
  overflow-wrap: anywhere;
}

.approval-item h3 {
  margin: 0 0 10px;
}

.approval-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  margin-top: 14px;
}

.approve-button {
  background: #16783b;
}

button:disabled {
  opacity: 0.6;
  cursor: wait;
}

.event-modal-backdrop {
  position: fixed;
  z-index: 1000;
  inset: 0;
  display: grid;
  place-items: center;
  padding: 20px;
  overflow-y: auto;
  background: rgba(15, 30, 55, 0.58);
}

.event-modal {
  position: relative;
  width: min(100%, 560px);
  max-height: calc(100vh - 40px);
  overflow-y: auto;
}

.event-modal h2 {
  margin: 0 42px 8px 0;
  color: var(--color-primary-start);
}

.selected-date {
  margin: 0 0 20px;
  color: #4f5c72;
  font-weight: 600;
}

.modal-close {
  position: absolute;
  top: 16px;
  right: 16px;
  width: 38px;
  height: 38px;
  padding: 0;
  background: #eef3f8;
  color: #334155;
  font-size: 1.5rem;
  line-height: 1;
}

.modal-actions {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
  margin-top: 20px;
}

.modal-actions .cancel-button {
  color: #334155;
  background: #eef3f8;
}

.form-error {
  margin: 0;
  color: #b42318;
}

.calendar-card .fc {
  border-radius: 16px;
  overflow: hidden;
}

.calendar-card :deep(.fc-daygrid-event) {
  margin: 3px 0;
  border: 0;
  background: transparent;
  white-space: normal;
}

.calendar-card :deep(.calendar-event-card) {
  display: grid;
  gap: 2px;
  padding: 5px 7px;
  border: 1px solid currentColor;
  border-radius: 6px;
  color: #176f96;
  font-size: 0.85rem;
  line-height: 1.25;
  white-space: normal;
}

.calendar-card :deep(.fc-event.booked-event .calendar-event-card) {
  color: #16783b;
  background: #e8f6ec;
  font-weight: 700;
}

.calendar-card :deep(.calendar-event-time) {
  font-size: 0.8rem;
}

.calendar-card :deep(.fc-toolbar) {
  gap: 10px;
  flex-wrap: wrap;
}

.calendar-card :deep(.fc-toolbar-title) {
  font-size: clamp(1.2rem, 4vw, 1.75rem);
}

.eyebrow {
  margin: 0 0 10px;
  text-transform: uppercase;
  letter-spacing: 0.12em;
  color: #d46b08;
  font-size: 0.8rem;
}

.lead {
  margin: 0 0 18px;
  line-height: 1.65;
  overflow-wrap: anywhere;
}

.details {
  display: grid;
  gap: 10px;
  margin-top: 20px;
  overflow-wrap: anywhere;
}

.form-row {
  display: grid;
  gap: 8px;
  margin-bottom: 16px;
}

.form-row label {
  font-weight: 600;
}

.date-time-row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 140px;
  gap: 10px;
}

input,
select,
textarea {
  width: 100%;
  padding: 12px 14px;
  border: 1px solid #d3dde8;
  border-radius: 12px;
  font-size: 1rem;
}

textarea {
  min-height: 100px;
  resize: vertical;
}

@media (max-width: 560px) {
  .date-time-row {
    grid-template-columns: 1fr;
  }
}

button {
  border: none;
  border-radius: 999px;
  padding: 12px 20px;
  color: white;
  background: linear-gradient(135deg, #DD4125 0%, #B22F1E 100%);
  cursor: pointer;
}

.table-frame {
  width: 100%;
  max-height: 60vh;
  overflow: auto;
  margin-top: 20px;
  border: 1px solid #eef2f7;
  border-radius: 12px;
}

table {
  width: 100%;
  border-collapse: collapse;
  min-width: 760px;
}

thead th {
  position: sticky;
  top: 0;
  z-index: 1;
  background: white;
  text-align: left;
  padding: 12px;
  border-bottom: 2px solid rgba(34, 85, 179, 0.16);
  color: var(--color-primary-start);
}

tbody td {
  padding: 14px 12px;
  border-bottom: 1px solid #eef2f7;
}

.delete-button {
  border: none;
  color: #DD4125;
  background: transparent;
  cursor: pointer;
  font-weight: 700;
}

@media (max-width: 760px) {
  .dashboard {
    gap: 16px;
    padding: 88px 12px 32px;
  }

  .dashboard-card,
  .approvals-card,
  .table-card,
  .calendar-card,
  .event-modal {
    padding: 18px;
    border-radius: 16px;
  }

  .dashboard-card h1,
  .calendar-card h2,
  .table-card h2 {
    font-size: 1.55rem;
    line-height: 1.2;
  }

  .calendar-card :deep(.fc-header-toolbar) {
    align-items: stretch;
    flex-direction: column;
  }

  .calendar-card :deep(.fc-toolbar-chunk) {
    display: flex;
    justify-content: center;
  }

  .calendar-card :deep(.fc-button) {
    padding: 0.35rem 0.5rem;
    font-size: 0.82rem;
  }

  .table-frame {
    border: none;
  }

  table,
  thead,
  tbody,
  tr,
  td {
    display: block;
    width: 100%;
    min-width: 0;
  }

  thead {
    display: none;
  }

  tbody {
    display: grid;
    gap: 12px;
  }

  tbody tr {
    padding: 14px;
    border: 1px solid #e5eaf0;
    border-radius: 14px;
    background: #fff;
    box-shadow: 0 10px 24px rgba(34, 85, 179, 0.08);
  }

  tbody td {
    display: grid;
    grid-template-columns: 96px minmax(0, 1fr);
    gap: 12px;
    padding: 8px 0;
    border-bottom: 1px solid #eef2f7;
    overflow-wrap: anywhere;
  }

  tbody td::before {
    content: attr(data-label);
    color: var(--color-primary-start);
    font-weight: 700;
  }

  tbody td:last-child {
    display: block;
    border-bottom: none;
    padding-top: 12px;
  }

  tbody td:last-child::before {
    content: none;
  }
}

@media (max-width: 480px) {
  input,
  select,
  textarea {
    font-size: 0.95rem;
    padding: 11px 12px;
  }

  button {
    width: 100%;
  }

  .delete-button {
    width: auto;
  }
}
</style>
