import { useState } from 'react';
import { Head } from '@inertiajs/react';
import DashboardLayout from '@/Layouts/DashboardLayout';
import { Search, ChevronDown, ChevronUp } from 'lucide-react';

interface FAQItem {
    id: string;
    category: string;
    question: string;
    answer: string;
}

const faqData: FAQItem[] = [
    {
        id: 'faq-1',
        category: 'Cargo & Shipping',
        question: 'How does real-time cargo status tracking work?',
        answer: 'Cargo status is monitored automatically through the Cargo Monitoring module. Whenever field workers update status at a designated checkpoint, the system immediately syncs the latest status to the supervisor monitoring board and customer portal.',
    },
    {
        id: 'faq-2',
        category: 'Cargo & Shipping',
        question: 'What should be done if cargo experiences a checkpoint delay?',
        answer: 'If an unexpected delay occurs beyond the estimated schedule, field personnel must enter an issue note in the Worker Sessions module. This note will automatically trigger an alert on the Checkpoint Monitoring page for supervisor escalation.',
    },
    {
        id: 'faq-3',
        category: 'Documents & Verification',
        question: 'How long does document verification take by a Supervisor?',
        answer: 'Verification of PIB, Manifest, and Bill of Lading documents is conducted regularly. The Standard Operating Procedure (SOP) timeline for document verification is completed within a maximum of 1x24 business hours after documents are uploaded by operational staff.',
    },
    {
        id: 'faq-4',
        category: 'Documents & Verification',
        question: 'What is the procedure if a document is rejected?',
        answer: 'Rejected documents will display the reason for rejection in the Verify Documents module. Staff can click on the rejection details, correct the document according to revision remarks, and re-upload through the Submit Documents module.',
    },
    {
        id: 'faq-5',
        category: 'Account & Access',
        question: 'How do I change my password or update profile information?',
        answer: 'Click your profile name in the upper-right corner of the screen, then select \"Edit Profile\". On that page, you can independently update your name, email, and account password.',
    },
    {
        id: 'faq-6',
        category: 'Account & Access',
        question: 'Who is authorized to add or deactivate staff accounts?',
        answer: 'Adding and deactivating staff accounts as well as configuring role access permissions is authorized exclusively for Super Admins via the Account Management module.',
    },
];

const categories = ['All', 'Cargo & Shipping', 'Documents & Verification', 'Account & Access'];

export default function HelpCenter() {
    const [searchQuery, setSearchQuery] = useState('');
    const [selectedCategory, setSelectedCategory] = useState('All');
    const [expandedFaq, setExpandedFaq] = useState<string | null>('faq-1');

    const filteredFaqs = faqData.filter((faq) => {
        const matchesCategory = selectedCategory === 'All' || faq.category === selectedCategory;
        const matchesSearch =
            faq.question.toLowerCase().includes(searchQuery.toLowerCase()) ||
            faq.answer.toLowerCase().includes(searchQuery.toLowerCase());
        return matchesCategory && matchesSearch;
    });

    return (
        <DashboardLayout title="Help Center - GTD Logistics">
            <Head title="Help Center - GTD Logistics" />

            <div className="max-w-5xl mx-auto space-y-10 pb-12">
                {/* -- Header & Search -- */}
                <div className="text-center space-y-4 pt-4">
                    <span className="inline-block px-3 py-1 rounded-full bg-slate-100 border border-slate-200/80 text-[11px] font-bold text-slate-600 uppercase tracking-widest">
                        Help Center & Support
                    </span>
                    <h1 className="text-2xl sm:text-3xl font-extrabold text-slate-900 tracking-tight">
                        How can we assist your operations today?
                    </h1>
                    <p className="text-sm text-slate-500 max-w-xl mx-auto leading-relaxed">
                        Find quick answers regarding cargo tracking, document verification procedures, and GTD system usage.
                    </p>

                    {/* Clean Search Input */}
                    <div className="max-w-md mx-auto relative pt-2">
                        <div className="relative flex items-center">
                            <Search className="absolute left-4 text-slate-400" size={18} />
                            <input
                                type="text"
                                value={searchQuery}
                                onChange={(e) => setSearchQuery(e.target.value)}
                                placeholder="Search issues, documents, or keywords..."
                                className="w-full pl-11 pr-4 py-3 bg-white rounded-2xl border border-slate-200/80 text-sm text-slate-900 placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-slate-900 shadow-xs"
                            />
                        </div>
                    </div>
                </div>

                {/* -- Category Tabs -- */}
                <div className="flex flex-wrap items-center justify-center gap-2">
                    {categories.map((category) => (
                        <button
                            key={category}
                            type="button"
                            onClick={() => setSelectedCategory(category)}
                            className={`px-4 py-2 rounded-xl text-xs font-semibold transition-all cursor-pointer ${
                                selectedCategory === category
                                    ? 'bg-slate-900 text-white shadow-sm'
                                    : 'bg-white text-slate-600 border border-slate-200/80 hover:bg-slate-50'
                            }`}
                        >
                            {category}
                        </button>
                    ))}
                </div>

                {/* -- Clean Modern Accordion FAQ -- */}
                <div className="bg-white rounded-3xl border border-slate-200/80 p-6 sm:p-8 shadow-xs space-y-4">
                    <div className="border-b border-slate-100 pb-4 mb-2">
                        <h2 className="text-base font-bold text-slate-900">Frequently Asked Questions</h2>
                        <p className="text-xs text-slate-500 mt-0.5">Quick guides and answers for common operational issues.</p>
                    </div>

                    {filteredFaqs.length > 0 ? (
                        <div className="divide-y divide-slate-100">
                            {filteredFaqs.map((faq) => {
                                const isExpanded = expandedFaq === faq.id;
                                return (
                                    <div key={faq.id} className="py-4">
                                        <button
                                            type="button"
                                            onClick={() => setExpandedFaq(isExpanded ? null : faq.id)}
                                            className="w-full flex items-center justify-between text-left gap-4 cursor-pointer group"
                                        >
                                            <span className="text-sm font-semibold text-slate-800 group-hover:text-slate-900 transition-colors">
                                                {faq.question}
                                            </span>
                                            <div className="w-7 h-7 rounded-lg bg-slate-50 border border-slate-200/60 flex items-center justify-center shrink-0 text-slate-500">
                                                {isExpanded ? <ChevronUp size={16} /> : <ChevronDown size={16} />}
                                            </div>
                                        </button>

                                        {isExpanded && (
                                            <div className="mt-3 text-xs sm:text-sm text-slate-600 leading-relaxed bg-slate-50/70 rounded-2xl p-4 border border-slate-100">
                                                {faq.answer}
                                            </div>
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    ) : (
                        <div className="text-center py-8 text-xs text-slate-400">
                            No questions match your search.
                        </div>
                    )}
                </div>

                {/* -- Clean Support Contact Section -- */}
                <div className="bg-slate-900 text-white rounded-3xl p-6 sm:p-8 space-y-6">
                    <div className="space-y-2 max-w-2xl">
                        <span className="text-[10px] font-bold uppercase tracking-widest text-amber-400">
                            24/7 Support Desk
                        </span>
                        <h3 className="text-xl font-bold tracking-tight">Contact Operations Team</h3>
                        <p className="text-xs text-slate-300 leading-relaxed">
                            If you require urgent assistance outside standard operating hours, the GTD support team is ready to help.
                        </p>
                    </div>

                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-5 border-t border-slate-800 pt-5 text-xs">
                        <div>
                            <p className="text-[10px] text-slate-400 font-semibold uppercase">Support Email</p>
                            <p className="font-semibold text-slate-200 mt-0.5">support@gtd-logistics.com</p>
                        </div>
                        <div>
                            <p className="text-[10px] text-slate-400 font-semibold uppercase">Operations Hotline</p>
                            <p className="font-semibold text-slate-200 mt-0.5">+62 21 8000 9988</p>
                        </div>
                        <div>
                            <p className="text-[10px] text-slate-400 font-semibold uppercase">Helpdesk Hours</p>
                            <p className="font-semibold text-slate-200 mt-0.5">Monday - Sunday: 24 Hours Non-Stop</p>
                        </div>
                    </div>
                </div>
            </div>
        </DashboardLayout>
    );
}
