<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from "vue";
import L from "leaflet";
import "leaflet/dist/leaflet.css";
import OccupancyMeter from "../../components/OccupancyMeter.vue";
import StatusBadge from "../../components/StatusBadge.vue";
import api from "../../api";
import { showToast } from "../../composables/toast.js";
import { mapCenter, purokNumber } from "../../utils/mappers.js";
import { puroks } from "../../utils/options.js";
import { focusFirstError } from "../../utils/validation.js";

// Barangay Ampayon, Butuan City center coordinates
const AMPAYON_COORDS = [8.9555, 125.6035];

const centers = ref([]);
const loading = ref(true);
const loadError = ref("");

// ----- Map & Live Geolocation state -----
const mapContainer = ref(null);
let map = null;
let markersLayer = null;
let userLayer = null;
let pickerMarker = null;
let watchId = null;
let initialBoundsFitted = false;

const userLocation = ref(null); // { lat, lng, accuracy }
const isTracking = ref(false);
const followUser = ref(true);
const locationError = ref("");

// ----- Pinning an existing center -----
const pinningCenterId = ref(null);
const savingPin = ref(false);

// ----- Add center form -----
const showForm = ref(false);
const saving = ref(false);
const form = reactive({ name: "", capacity: "", latitude: "", longitude: "", puroks: [] });
const errors = reactive({});

// ----- People arriving / leaving -----
const people = reactive({});
const countErrors = reactive({});
const busyCenter = ref(null);

// Haversine formula: distance in kilometers between two lat/lng points
function getDistanceKm(lat1, lon1, lat2, lon2) {
  const R = 6371;
  const dLat = ((lat2 - lat1) * Math.PI) / 180;
  const dLon = ((lon2 - lon1) * Math.PI) / 180;
  const a =
    Math.sin(dLat / 2) * Math.sin(dLat / 2) +
    Math.cos((lat1 * Math.PI) / 180) *
      Math.cos((lat2 * Math.PI) / 180) *
      Math.sin(dLon / 2) *
      Math.sin(dLon / 2);
  return R * 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
}

const centersWithDistance = computed(() => {
  return centers.value.map((center) => {
    const hasCoords = center.latitude != null && center.longitude != null;
    const distanceKm =
      userLocation.value && hasCoords
        ? getDistanceKm(userLocation.value.lat, userLocation.value.lng, center.latitude, center.longitude)
        : null;
    return { ...center, hasCoords, distanceKm };
  });
});

const nearestCenter = computed(() => {
  if (!userLocation.value) return null;
  const candidates = centersWithDistance.value.filter((c) => c.distanceKm !== null);
  if (candidates.length === 0) return null;

  const available = candidates.filter((c) => c.occupants < c.capacity);
  const pool = available.length > 0 ? available : candidates;
  return pool.reduce((closest, curr) => (curr.distanceKm < closest.distanceKm ? curr : closest));
});

const pinningCenter = computed(() =>
  centers.value.find((c) => c.id === pinningCenterId.value) ?? null
);

function formatDistance(km) {
  if (km == null) return "";
  return km < 1 ? `${Math.round(km * 1000)} m` : `${km.toFixed(2)} km`;
}

function initMap() {
  if (!mapContainer.value || map) return;

  map = L.map(mapContainer.value).setView(AMPAYON_COORDS, 16);
  L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", {
    attribution: "&copy; OpenStreetMap contributors",
    maxZoom: 19,
  }).addTo(map);

  markersLayer = L.layerGroup().addTo(map);
  userLayer = L.layerGroup().addTo(map);

  // Stop auto-centering if user manually drags the map so they can look around freely
  map.on("dragstart", () => {
    followUser.value = false;
  });

  map.on("click", async (e) => {
    const lat = Number(e.latlng.lat.toFixed(6));
    const lng = Number(e.latlng.lng.toFixed(6));

    if (pinningCenterId.value !== null) {
      await saveExistingPin(pinningCenterId.value, lat, lng);
      return;
    }

    if (showForm.value) {
      form.latitude = lat;
      form.longitude = lng;
      updatePickerMarker();
    }
  });

  renderMapMarkers();
}

function startPinning(center) {
  showForm.value = false;
  pinningCenterId.value = pinningCenterId.value === center.id ? null : center.id;
  if (pinningCenterId.value && mapContainer.value) {
    mapContainer.value.scrollIntoView({ behavior: "smooth", block: "center" });
  }
}

async function saveExistingPin(centerId, latitude, longitude) {
  savingPin.value = true;
  try {
    const { data } = await api.patch(`/evacuation-centers/${centerId}/coordinates`, {
      latitude,
      longitude,
    });
    const index = centers.value.findIndex((item) => item.id === centerId);
    if (index !== -1) {
      centers.value[index] = mapCenter(data);
    }
    pinningCenterId.value = null;
    showToast("Map pin saved.");
  } catch (e) {
    showToast("Could not save pin coordinates. Please try again.");
  } finally {
    savingPin.value = false;
  }
}

function updatePickerMarker() {
  if (!map) return;
  if (pickerMarker) {
    map.removeLayer(pickerMarker);
    pickerMarker = null;
  }
  const lat = Number(form.latitude);
  const lng = Number(form.longitude);
  if (showForm.value && form.latitude !== "" && form.longitude !== "" && !Number.isNaN(lat) && !Number.isNaN(lng)) {
    pickerMarker = L.circleMarker([lat, lng], {
      radius: 10,
      color: "#d97706",
      fillColor: "#f59e0b",
      fillOpacity: 0.9,
    })
      .bindPopup("New center pin")
      .addTo(map);
  }
}

function renderMapMarkers() {
  if (!map || !markersLayer || !userLayer) return;

  markersLayer.clearLayers();
  userLayer.clearLayers();

  const bounds = [];
  const nearestId = nearestCenter.value?.id;

  centersWithDistance.value.forEach((center) => {
    if (!center.hasCoords) return;

    const isNearest = center.id === nearestId;
    const isFull = center.occupants >= center.capacity;
    const color = isFull ? "#dc2626" : "#16a34a";

    const marker = L.circleMarker([center.latitude, center.longitude], {
      radius: isNearest ? 13 : 10,
      color: isNearest ? "#065f46" : "#ffffff",
      weight: isNearest ? 3 : 2,
      fillColor: color,
      fillOpacity: 0.9,
    });

    const distText = center.distanceKm != null ? `<br><strong>Distance:</strong> ${formatDistance(center.distanceKm)}` : "";
    const nearestBadge = isNearest ? `<br><span style="color:#16a34a;font-weight:700;">★ Nearest Available Center</span>` : "";

    marker.bindPopup(
      `<strong>${center.name}</strong>${nearestBadge}<br>` +
        `Occupancy: ${center.occupants} / ${center.capacity} (${center.status})` +
        distText
    );

    marker.addTo(markersLayer);
    bounds.push([center.latitude, center.longitude]);
  });

  if (userLocation.value) {
    const { lat, lng, accuracy } = userLocation.value;

    // Subtle GPS accuracy ring
    if (accuracy && accuracy < 300) {
      L.circle([lat, lng], {
        radius: accuracy,
        color: "#0ea5e9",
        weight: 1,
        fillColor: "#0ea5e9",
        fillOpacity: 0.12,
      }).addTo(userLayer);
    }

    // Live blue location dot
    L.circleMarker([lat, lng], {
      radius: 9,
      color: "#ffffff",
      weight: 3,
      fillColor: "#0ea5e9",
      fillOpacity: 1,
    })
      .bindPopup("<strong>Your live location</strong>")
      .addTo(userLayer);

    bounds.push([lat, lng]);

    // Dashed route line to the nearest available center
    if (nearestCenter.value) {
      L.polyline(
        [
          [lat, lng],
          [nearestCenter.value.latitude, nearestCenter.value.longitude],
        ],
        { color: "#16a34a", weight: 3, dashArray: "6, 8" }
      ).addTo(userLayer);
    }

    // Smoothly pan the camera as you move when follow mode is active
    if (followUser.value && initialBoundsFitted) {
      map.panTo([lat, lng], { animate: true });
    }
  }

  // Fit bounds once when data first loads, then let followUser pan smoothly
  if (!initialBoundsFitted) {
    if (bounds.length > 0) {
      map.fitBounds(bounds, { padding: [40, 40], maxZoom: 16 });
      if (userLocation.value) initialBoundsFitted = true;
    } else {
      map.setView(AMPAYON_COORDS, 16);
    }
  }
}

function startLiveTracking() {
  if (!navigator.geolocation) {
    locationError.value = "Geolocation is not supported by your browser.";
    return;
  }

  locationError.value = "";
  followUser.value = true;

  // Re-center immediately if we already have coordinates
  if (userLocation.value && map) {
    map.setView([userLocation.value.lat, userLocation.value.lng], 16, { animate: true });
  }

  if (watchId !== null) return; // Watcher is already running

  isTracking.value = true;
  watchId = navigator.geolocation.watchPosition(
    (pos) => {
      userLocation.value = {
        lat: pos.coords.latitude,
        lng: pos.coords.longitude,
        accuracy: pos.coords.accuracy,
      };
      isTracking.value = true;
      locationError.value = "";
      renderMapMarkers();
    },
    (err) => {
      isTracking.value = false;
      watchId = null;
      locationError.value =
        err.code === 1
          ? "Location permission denied. Allow location access in your browser for live tracking."
          : "GPS signal unavailable. Retrying…";
    },
    {
      enableHighAccuracy: true,
      maximumAge: 0, // Always request fresh GPS coordinates
      timeout: 15000,
    }
  );
}

function stopLiveTracking() {
  if (watchId !== null && navigator.geolocation) {
    navigator.geolocation.clearWatch(watchId);
    watchId = null;
  }
  isTracking.value = false;
}

watch([centers, userLocation], () => {
  renderMapMarkers();
}, { deep: true });

watch(showForm, (open) => {
  if (open) pinningCenterId.value = null;
  if (!open && pickerMarker && map) {
    map.removeLayer(pickerMarker);
    pickerMarker = null;
  }
});

onMounted(async () => {
  try {
    const { data } = await api.get("/evacuation-centers");
    centers.value = data.map(mapCenter);
  } catch (e) {
    loadError.value = "Could not load the evacuation centers. Please try again.";
  } finally {
    loading.value = false;
    await nextTick();
    initMap();
    startLiveTracking();
  }
});

onBeforeUnmount(() => {
  stopLiveTracking();
  if (map) {
    map.remove();
    map = null;
  }
});

function clearError(fieldId) {
  errors[fieldId] = "";
}

async function addCenter() {
  errors["center-name"] = form.name.trim() === "" ? "Enter the name of the center." : "";
  errors["center-capacity"] = Number(form.capacity) >= 1 ? "" : "Enter how many people the center can hold.";

  if (focusFirstError(errors, ["center-name", "center-capacity"])) return;

  saving.value = true;
  try {
    const { data } = await api.post("/evacuation-centers", {
      name: form.name.trim(),
      capacity: Number(form.capacity),
      latitude: form.latitude !== "" ? Number(form.latitude) : null,
      longitude: form.longitude !== "" ? Number(form.longitude) : null,
      puroks: form.puroks.map(purokNumber),
    });
    centers.value.push(mapCenter(data));
    form.name = "";
    form.capacity = "";
    form.latitude = "";
    form.longitude = "";
    form.puroks = [];
    showForm.value = false;
    showToast("Evacuation center added.");
  } catch (e) {
    const apiErrors = e.response?.data?.errors;
    if (apiErrors?.name) errors["center-name"] = apiErrors.name[0];
    else if (apiErrors?.capacity) errors["center-capacity"] = apiErrors.capacity[0];
    else showToast("The center was NOT saved. Please try again.");
  } finally {
    saving.value = false;
  }
}

async function updateOccupants(center, action) {
  const count = Number(people[center.id]);

  if (!Number.isInteger(count) || count < 1) {
    countErrors[center.id] = "Enter the number of people (1 or more).";
    return;
  }

  countErrors[center.id] = "";
  busyCenter.value = center.id;
  try {
    const { data } = await api.patch(`/evacuation-centers/${center.id}/occupants`, { action, people: count });
    const index = centers.value.findIndex((item) => item.id === center.id);
    centers.value[index] = mapCenter(data);
    people[center.id] = "";
    showToast(action === "check_in" ? `${count} checked in.` : `${count} checked out.`);
  } catch (e) {
    countErrors[center.id] = e.response?.data?.errors?.people?.[0] ?? "Not saved. Please try again.";
  } finally {
    busyCenter.value = null;
  }
}
</script>

<template>
  <div class="page">
    <div class="page-head">
      <div>
        <h2 class="page-subtitle">Barangay Ampayon Evacuation Centers &amp; Live Map</h2>
      </div>
      <div class="button-row no-margin">
        <button type="button" class="btn btn-outline" @click="startLiveTracking">
          {{ followUser && isTracking ? "● Live GPS Active" : "Re-center on me" }}
        </button>
        <button type="button" class="btn btn-primary" :aria-expanded="showForm" @click="showForm = !showForm">
          {{ showForm ? "Close" : "Add center" }}
        </button>
      </div>
    </div>

    <section v-if="showForm" class="card section-gap-bottom">
      <div class="card-head">
        <h2>New evacuation center</h2>
        <p>Click anywhere on the Barangay Ampayon map below to set its pin coordinates.</p>
      </div>

      <form novalidate @submit.prevent="addCenter">
        <div class="filters">
          <div class="field">
            <label for="center-name">Name of the center</label>
            <input
              id="center-name" v-model="form.name" type="text" aria-describedby="center-name-error"
              :aria-invalid="errors['center-name'] ? 'true' : null" @input="clearError('center-name')"
            >
            <p v-if="errors['center-name']" id="center-name-error" class="field-error">{{ errors["center-name"] }}</p>
          </div>
          <div class="field">
            <label for="center-capacity">Capacity (people)</label>
            <input
              id="center-capacity" v-model="form.capacity" type="number" min="1" inputmode="numeric"
              aria-describedby="center-capacity-error"
              :aria-invalid="errors['center-capacity'] ? 'true' : null" @input="clearError('center-capacity')"
            >
            <p v-if="errors['center-capacity']" id="center-capacity-error" class="field-error">{{ errors["center-capacity"] }}</p>
          </div>
        </div>

        <div class="filters">
          <div class="field">
            <label for="center-lat">Latitude</label>
            <input
              id="center-lat" v-model="form.latitude" type="number" step="any" placeholder="e.g. 8.9554"
              @input="updatePickerMarker"
            >
          </div>
          <div class="field">
            <label for="center-lng">Longitude</label>
            <input
              id="center-lng" v-model="form.longitude" type="number" step="any" placeholder="e.g. 125.6039"
              @input="updatePickerMarker"
            >
          </div>
        </div>

        <fieldset class="check-group">
          <legend>Puroks served (optional)</legend>
          <label v-for="purok in puroks" :key="purok" class="check-item">
            <input v-model="form.puroks" type="checkbox" :value="purok"> {{ purok }}
          </label>
        </fieldset>

        <button type="submit" class="btn btn-primary" :disabled="saving">Save center</button>
      </form>
    </section>

    <p v-if="loading" role="status">Loading evacuation centers…</p>
    <p v-else-if="loadError" class="field-error" role="alert">{{ loadError }}</p>

    <template v-else>
      <section class="card section-gap-bottom">
        <div class="card-head">
          <div>
            <h2>
              Barangay Ampayon Evacuation Map
              <span v-if="isTracking" class="live-badge">LIVE</span>
            </h2>
            <p v-if="pinningCenter" class="pin-mode-banner">
              Click on the map to set the exact location for <strong>{{ pinningCenter.name }}</strong>
              <button type="button" class="btn-link" @click="pinningCenterId = null">(Cancel)</button>
            </p>
            <p v-else-if="nearestCenter" class="nearest-banner">
              Nearest available center: <strong>{{ nearestCenter.name }}</strong>
              ({{ formatDistance(nearestCenter.distanceKm) }} away — {{ nearestCenter.capacity - nearestCenter.occupants }} spaces left)
            </p>
            <p v-else-if="locationError" class="field-error">{{ locationError }}</p>
            <p v-else class="list-meta">Click “Pin on map” on any center card to place or move its marker.</p>
          </div>
        </div>

        <div ref="mapContainer" class="evac-map" :class="{ 'crosshair-cursor': pinningCenterId !== null || showForm }"></div>

        <div class="map-legend">
          <span><i class="legend-dot dot-user"></i> Your live location</span>
          <span><i class="legend-dot dot-open"></i> Available center</span>
          <span><i class="legend-dot dot-full"></i> Full center</span>
        </div>
      </section>

      <p v-if="centers.length === 0" class="list-meta">No evacuation centers yet. Use “Add center” to create one.</p>

      <div v-else class="grid grid-2">
        <section
          v-for="center in centersWithDistance"
          :key="center.id"
          class="card"
          :class="{ 'nearest-card': nearestCenter && center.id === nearestCenter.id }"
        >
          <div class="center-row">
            <div>
              <h2 class="card-title">{{ center.name }}</h2>
              <span v-if="nearestCenter && center.id === nearestCenter.id" class="nearest-pill">
                Nearest ({{ formatDistance(center.distanceKm) }})
              </span>
              <span v-else-if="center.distanceKm != null" class="distance-pill">
                {{ formatDistance(center.distanceKm) }} away
              </span>
            </div>
            <StatusBadge :value="center.status" />
          </div>

          <p class="list-meta">
            {{ center.serves.length ? "Serves " + center.serves.join(", ") : "No Puroks assigned yet" }}
            <span>
              · {{ center.hasCoords ? `${center.latitude.toFixed(4)}, ${center.longitude.toFixed(4)}` : "No map pin set" }}
            </span>
          </p>

          <OccupancyMeter :occupants="center.occupants" :capacity="center.capacity" :label="center.name + ' occupancy'" />

          <div class="field count-field">
            <label :for="'people-' + center.id">People arriving or leaving</label>
            <input
              :id="'people-' + center.id" v-model="people[center.id]" type="number" min="1" inputmode="numeric"
              placeholder="Number of people" :aria-describedby="'people-error-' + center.id"
              :aria-invalid="countErrors[center.id] ? 'true' : null" @input="countErrors[center.id] = ''"
            >
            <p v-if="countErrors[center.id]" :id="'people-error-' + center.id" class="field-error">{{ countErrors[center.id] }}</p>
          </div>
          <div class="button-row no-margin">
            <button type="button" class="btn btn-primary" :disabled="busyCenter === center.id" @click="updateOccupants(center, 'check_in')">
              Check in
            </button>
            <button type="button" class="btn btn-outline" :disabled="busyCenter === center.id" @click="updateOccupants(center, 'check_out')">
              Check out
            </button>
            <button type="button" class="btn btn-outline" :disabled="savingPin" @click="startPinning(center)">
              {{ pinningCenterId === center.id ? "Cancel pin" : center.hasCoords ? "Move pin" : "Pin on map" }}
            </button>
          </div>
        </section>
      </div>
    </template>
  </div>
</template>

<style scoped>
.evac-map {
  width: 100%;
  height: 380px;
  border-radius: 8px;
  border: 1px solid #e5e7eb;
  z-index: 1;
}

.crosshair-cursor {
  cursor: crosshair;
}

.live-badge {
  display: inline-block;
  vertical-align: middle;
  margin-left: 8px;
  padding: 2px 7px;
  border-radius: 999px;
  background-color: #dbeafe;
  color: #1d4ed8;
  font-size: 0.7rem;
  font-weight: 800;
  letter-spacing: 0.04em;
}

.nearest-banner {
  color: #15803d;
  margin-top: 4px;
}

.pin-mode-banner {
  color: #b45309;
  margin-top: 4px;
  font-weight: 600;
}

.btn-link {
  background: none;
  border: none;
  color: #dc2626;
  text-decoration: underline;
  cursor: pointer;
  margin-left: 6px;
}

.nearest-card {
  border: 2px solid #16a34a;
}

.nearest-pill {
  display: inline-block;
  margin-top: 4px;
  padding: 2px 8px;
  border-radius: 999px;
  background-color: #dcfce7;
  color: #166534;
  font-size: 0.78rem;
  font-weight: 700;
}

.distance-pill {
  display: inline-block;
  margin-top: 4px;
  padding: 2px 8px;
  border-radius: 999px;
  background-color: #f3f4f6;
  color: #4b5563;
  font-size: 0.78rem;
  font-weight: 600;
}

.map-legend {
  display: flex;
  flex-wrap: wrap;
  gap: 16px;
  margin-top: 10px;
  font-size: 0.8rem;
  color: #4b5563;
}

.legend-dot {
  display: inline-block;
  width: 10px;
  height: 10px;
  border-radius: 50%;
  margin-right: 5px;
}

.dot-user {
  background-color: #0ea5e9;
}

.dot-open {
  background-color: #16a34a;
}

.dot-full {
  background-color: #dc2626;
}
</style>