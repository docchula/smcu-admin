<template>
    <app-layout>
        <Head title="เปรียบเทียบนิสิต"/>
        <template #header>
            <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                เปรียบเทียบนิสิต
            </h2>
        </template>

        <div class="max-w-7xl mx-auto py-10 sm:px-6 lg:px-8">
            <div class="bg-white shadow-sm sm:rounded-lg p-4 mb-6">
                <search-input v-model="projectKeyword" :status="searchMessage" placeholder="ค้นหาโครงการ (ชื่อ หรือเลขที่ เช่น 2568-12)"/>
                <ul v-if="searchResults.length" class="mt-2 divide-y divide-gray-100 border border-gray-200 rounded-md">
                    <li v-for="project in searchResults" :key="project.id">
                        <button
                            class="w-full flex items-center gap-2 px-3 py-2 text-left text-sm hover:bg-yellow-50 disabled:text-gray-400 disabled:hover:bg-white cursor-pointer disabled:cursor-default"
                            :disabled="isSelected(project.id)"
                            @click="addProject(project)"
                        >
                            <PlusIcon class="h-4 w-4 shrink-0 text-yellow-600" aria-hidden="true"/>
                            <span class="text-gray-500">{{ project.year }}-{{ project.number }}</span>
                            <span class="grow">{{ project.name }}</span>
                            <span class="text-xs text-gray-500">{{ formatPeriod(project) }}</span>
                        </button>
                    </li>
                </ul>
                <div v-if="projects.length" class="mt-4 flex flex-wrap gap-2">
                    <span v-for="project in projects" :key="project.id"
                          class="inline-flex items-center gap-1 rounded-full bg-yellow-100 text-yellow-800 pl-3 pr-1 py-1 text-sm">
                        {{ project.year }}-{{ project.number }} {{ project.name }}
                        <button class="rounded-full p-0.5 hover:bg-yellow-200 cursor-pointer" title="นำออก" @click="removeProject(project.id)">
                            <XMarkIcon class="h-4 w-4" aria-hidden="true"/>
                        </button>
                    </span>
                </div>
                <p v-else class="mt-4 text-sm text-gray-500">ค้นหาและเลือกโครงการที่ต้องการเปรียบเทียบ</p>
            </div>

            <div v-if="projects.length" class="shadow-sm overflow-x-auto border-b border-gray-200 sm:rounded-lg">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                    <tr>
                        <th scope="col" class="px-2 py-2 md:px-4 md:py-3 text-left text-xs font-medium text-gray-500 tracking-wider">
                            รหัสนิสิต
                        </th>
                        <th scope="col" class="px-2 py-2 md:px-4 md:py-3 text-left text-xs font-medium text-gray-500 tracking-wider">
                            ชื่อ
                        </th>
                        <th v-for="project in projects" :key="project.id" scope="col"
                            class="px-2 py-2 md:px-4 md:py-3 text-center text-xs font-medium text-gray-500 tracking-wider min-w-32">
                            <Link :href="route('projects.show', {project: project.id})" class="text-gray-700 hover:underline">
                                {{ project.name }}
                            </Link>
                            <span class="pl-2 font-normal">({{ participantCounts[project.id] ?? 0 }} คน)</span>
                            <div class="font-normal text-gray-400">{{ formatPeriod(project) }}</div>
                        </th>
                    </tr>
                    </thead>
                    <tbody v-for="group in studentGroups" :key="group.prefix" class="bg-white divide-y divide-gray-200">
                    <tr class="bg-gray-100">
                        <th :colspan="projects.length + 2" scope="colgroup" class="px-2 py-1 md:px-4 text-left text-sm font-semibold text-gray-700">
                            {{ group.prefix ? `รหัส ${group.prefix}` : 'ไม่มีรหัสนิสิต' }}
                            <span class="font-normal text-gray-500">({{ group.students.length }} คน)</span>
                        </th>
                    </tr>
                    <tr v-for="student in group.students" :key="student.id">
                        <td class="px-2 py-2 md:px-4 text-sm text-gray-500">{{ student.student_id }}</td>
                        <td class="px-2 py-2 md:px-4 text-sm">{{ student.name }}</td>
                        <td v-for="project in projects" :key="project.id" class="px-2 py-2 md:px-4 text-center text-sm">
                            <span v-if="student.participations[project.id]"
                                  :class="['inline-block rounded-full px-2 text-xs font-medium', TYPE_CLASSES[student.participations[project.id]]]">
                                {{ TYPE_LABELS[student.participations[project.id]] }}
                            </span>
                        </td>
                    </tr>
                    </tbody>
                    <tbody v-if="!students.length" class="bg-white">
                    <tr>
                        <td :colspan="projects.length + 2" class="px-4 py-6 text-center text-sm text-gray-500">ไม่มีผู้เข้าร่วมในโครงการที่เลือก</td>
                    </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </app-layout>
</template>

<script setup>
import AppLayout from '@/Layouts/AppLayout.vue'
import SearchInput from "@/Components/SearchInput.vue";
import {PlusIcon, XMarkIcon} from "@heroicons/vue/20/solid";
import {Head, Link, router} from '@inertiajs/vue3'
import {computed, ref, watch} from 'vue';
import {debounce} from "lodash/function";

const props = defineProps({
    projects: Array,
    students: Array,
});

const TYPE_LABELS = {organizer: 'รับผิดชอบ', staff: 'ปฏิบัติงาน', attendee: 'เข้าร่วม'};
const TYPE_CLASSES = {
    organizer: 'bg-red-100 text-red-800',
    staff: 'bg-blue-100 text-blue-800',
    attendee: 'bg-green-100 text-green-800',
};

const projectKeyword = ref('');
const searchMessage = ref('');
const searchResults = ref([]);

const studentGroups = computed(() => {
    const groups = [];
    for (const student of props.students) {
        const prefix = student.student_id ? String(student.student_id).substring(0, 2) : '';
        let group = groups.find((g) => g.prefix === prefix);
        if (!group) {
            group = {prefix, students: []};
            groups.push(group);
        }
        group.students.push(student);
    }
    return groups.sort((a, b) => (a.prefix === '') - (b.prefix === '') || a.prefix.localeCompare(b.prefix));
});

const participantCounts = computed(() => {
    const counts = {};
    for (const student of props.students) {
        for (const projectId of Object.keys(student.participations)) {
            counts[projectId] = (counts[projectId] ?? 0) + 1;
        }
    }
    return counts;
});

const formatPeriod = function (project) {
    return (project.period_start === project.period_end || !project.period_end)
        ? project.period_start
        : `${project.period_start} - ${project.period_end}`;
};

const isSelected = (projectId) => props.projects.some((p) => p.id === projectId);

const visitWithProjects = function (projectIds) {
    router.get(route('projects.compareParticipants'), {projects: projectIds}, {
        preserveState: true,
        preserveScroll: true,
    });
};

const addProject = function (project) {
    visitWithProjects([...props.projects.map((p) => p.id), project.id]);
};

const removeProject = function (projectId) {
    visitWithProjects(props.projects.map((p) => p.id).filter((id) => id !== projectId));
};

const searchProject = debounce(function (keyword) {
    searchMessage.value = 'กำลังค้นหา...';
    axios.get(route('projects.search', {keyword})).then((response) => {
        searchMessage.value = response.data.length ? '' : 'ไม่พบโครงการ';
        searchResults.value = response.data;
    }).catch((error) => {
        searchMessage.value = 'Error! Could not reach the API. ' + error;
    });
}, 500);

watch(projectKeyword, function (newValue) {
    if (newValue === '') {
        searchMessage.value = '';
        searchResults.value = [];
        return;
    } else if (newValue.length < 2 && isNaN(Number(newValue))) {
        searchMessage.value = 'กรุณากรอกคำค้นหาอย่างน้อย 2 ตัวอักษร';
        return;
    }
    searchMessage.value = 'กำลังพิมพ์...';
    searchProject(newValue);
});
</script>
