import type { ReactNode } from "react";

export default function ModuleTable({
    headings,
    children,
}: {
    headings: string[];
    children: ReactNode;
}) {
    return (
        <div className="max-w-full overflow-x-auto" aria-live="polite">
            <table className="w-full text-start">
                <thead>
                    <tr className="border-b">
                        {headings.map((label) => (
                            <th key={label} scope="col" className="p-3 text-start">
                                {label}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody className="[&>tr]:border-b [&>tr>td]:p-3">{children}</tbody>
            </table>
        </div>
    );
}
